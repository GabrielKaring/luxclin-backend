<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\DTOs\Auth\RefreshTokenRotationData;
use App\Exceptions\InvalidInvitationException;
use App\Repositories\Contracts\RefreshTokenRotationRepositoryInterface;
use App\Repositories\Contracts\TokenRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Support\RefreshTokenPayload;
use GuzzleHttp\Psr7\Response as Psr7Response;
use GuzzleHttp\Psr7\ServerRequest as Psr7Request;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Exceptions\OAuthServerException;
use Laravel\Passport\Http\Controllers\AccessTokenController;
use Laravel\Passport\Passport;
use Throwable;

class AuthService
{
    private const GRACE_CACHE_PREFIX = 'auth:refresh:grace:';

    private const LOCK_PREFIX = 'auth:refresh:lock:';

    private const LOCK_TTL_SECONDS = 10;

    private const LOCK_WAIT_SECONDS = 5;

    private const PURGE_LOCK_KEY = 'auth:oauth:purge';

    private const TOKEN_ENDPOINT = '/oauth/token';

    /** Recusas do servidor OAuth que não vêm da credencial apresentada pelo usuário. */
    private const NON_CREDENTIAL_OAUTH_ERRORS = ['invalid_client', 'unsupported_grant_type', 'server_error'];

    public function __construct(
        private readonly TokenRepositoryInterface $tokens,
        private readonly RefreshTokenRotationRepositoryInterface $rotations,
        private readonly Encrypter $encrypter,
        private readonly LoginThrottleService $loginThrottle,
        private readonly LoginLockService $loginLock,
        private readonly OAuthCleanupSignal $cleanupSignal,
        private readonly UserRepositoryInterface $users,
    ) {}

    public function login(string $email, string $password): array
    {
        $ip = (string) request()->ip();

        $this->loginThrottle->ensureNotWaiting($email, $ip);
        $this->loginLock->ensureNotLocked($email);

        $psrRequest = $this->tokenRequest([
            'grant_type' => 'password',
            'username' => $email,
            'password' => $password,
            'scope' => '*',
        ]);

        try {
            $response = app(AccessTokenController::class)->issueToken($psrRequest, new Psr7Response);
        } catch (OAuthServerException $e) {
            $this->refuseLogin($email, $ip, $this->oauthErrorOf($e->getResponse()->getContent()));
        }

        $data = json_decode($response->getContent(), true);

        if ($response->getStatusCode() !== 200) {
            $this->refuseLogin($email, $ip, $this->oauthErrorOf($response->getContent()));
        }

        $this->loginThrottle->clear($email);

        return $this->appendRefreshTokenExpiration($data);
    }

    private function refuseLogin(string $email, string $ip, ?string $oauthError): never
    {
        if (! in_array($oauthError, self::NON_CREDENTIAL_OAUTH_ERRORS, true)) {
            $failuresInWindow = $this->loginThrottle->recordFailure($email, $ip);

            $this->loginLock->registerFailures($email, $failuresInWindow);
        }

        $this->throwInvalidCredentials();
    }

    private function oauthErrorOf(string $body): ?string
    {
        $decoded = json_decode($body, true);

        $error = is_array($decoded) ? ($decoded['error'] ?? null) : null;

        return is_string($error) ? $error : null;
    }

    /**
     * Troca o convite de onboarding por uma sessão, pelo grant próprio.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidInvitationException
     */
    public function exchangeOnboardingInvitation(string $invitationToken): array
    {
        $psrRequest = $this->tokenRequest([
            'grant_type' => 'clinic_onboarding',
            'token' => $invitationToken,
        ]);

        try {
            $response = app(AccessTokenController::class)->issueToken($psrRequest, new Psr7Response);
        } catch (OAuthServerException $e) {
            Log::warning('Falha ao trocar convite de onboarding por sessão.', ['exception' => $e]);

            throw new InvalidInvitationException;
        }

        if ($response->getStatusCode() !== 200) {
            Log::warning('Troca de convite de onboarding recusada pelo servidor OAuth.', [
                'status' => $response->getStatusCode(),
            ]);

            throw new InvalidInvitationException;
        }

        return $this->appendRefreshTokenExpiration(json_decode($response->getContent(), true));
    }

    /**
     * O grant do Passport revoga o token apresentado ao emitir o par novo, então duas renovações
     * concorrentes com o mesmo token não empatam: a segunda encontraria um token já morto e
     * derrubaria uma sessão viva. A rotação é serializada por token e o par emitido fica guardado
     * por uma janela curta, para que a chamada perdedora receba o mesmo par em vez de uma recusa.
     */
    public function refresh(string $refreshToken): array
    {
        $payload = RefreshTokenPayload::tryFrom(
            $refreshToken,
            Passport::tokenEncryptionKey($this->encrypter),
        );

        if ($payload === null) {
            $this->throwInvalidCredentials();
        }

        $lock = Cache::lock(self::LOCK_PREFIX.$payload->refreshTokenId, self::LOCK_TTL_SECONDS);

        try {
            $data = $lock->block(
                self::LOCK_WAIT_SECONDS,
                fn (): array => $this->replayGracePeriod($payload->refreshTokenId)
                    ?? $this->rotate($refreshToken, $payload),
            );
        } catch (LockTimeoutException) {
            return $this->replayGracePeriod($payload->refreshTokenId) ?? $this->throwInvalidCredentials();
        }

        $this->cleanUpOAuthArtifacts();

        return $data;
    }

    /**
     * Encerra apenas a sessão que fez a chamada — sair num dispositivo não derruba os outros.
     *
     * O guard entrega um `AccessToken`, que é um envelope da requisição e não o model:
     * o id da linha só existe quando a autenticação veio de um token emitido de verdade.
     */
    public function logout(AccessToken $token): void
    {
        $accessTokenId = $token->oauth_access_token_id;

        if (! is_string($accessTokenId)) {
            return;
        }

        $this->tokens->revokeSession($accessTokenId);
    }

    /**
     * O par já emitido para este token, enquanto a janela de graça durar.
     *
     * @return array<string, mixed>|null
     */
    private function replayGracePeriod(string $refreshTokenId): ?array
    {
        $stored = Cache::get(self::GRACE_CACHE_PREFIX.$refreshTokenId);

        return $stored === null ? null : $this->encrypter->decrypt($stored);
    }

    /**
     * @return array<string, mixed>
     */
    private function rotate(string $refreshToken, RefreshTokenPayload $payload): array
    {
        $rotation = $this->rotations->findByRefreshToken($payload->refreshTokenId);

        if ($rotation !== null) {
            $this->refuseAlreadyRotated($rotation);
        }

        if ($this->users->find($payload->userId)?->is_active !== true) {
            $this->throwInvalidCredentials();
        }

        $data = $this->issueFromRefreshToken($refreshToken);

        $this->rotations->record($payload->refreshTokenId, $this->accessTokenIdOf($data['access_token']));

        Cache::put(
            self::GRACE_CACHE_PREFIX.$payload->refreshTokenId,
            $this->encrypter->encrypt($data),
            $this->graceSeconds(),
        );

        return $data;
    }

    /**
     * Reapresentar um token já trocado depois da janela é o sinal clássico de roubo: quem
     * detém a cópia legítima já seguiu com o par novo. A cadeia inteira cai, e só ela — as
     * outras sessões do usuário não têm relação com o token vazado.
     *
     * Dentro da janela sem par guardado (um `cache:clear` no meio, por exemplo) não há prova de
     * nada: a chamada é recusada, mas a sessão continua de pé.
     */
    private function refuseAlreadyRotated(RefreshTokenRotationData $rotation): never
    {
        if ($rotation->rotatedAt->diffInSeconds(now()) <= $this->graceSeconds()) {
            $this->throwInvalidCredentials();
        }

        $this->rotations->revokeFamily($rotation->familyId);

        throw new HttpResponseException(
            response()->json([
                'error' => true,
                'code' => 'REFRESH_TOKEN_REUSED',
                'message' => 'A sessão foi encerrada por reuso do token de renovação.',
            ], 401)
        );
    }

    /**
     * O escopo não é reenviado de propósito: a rotação não preserva o `*` concedido no login, e
     * pedi-lo de novo faria o grant comparar o `*` contra um token que já não tem o que conceder
     * — a renovação seguinte morreria. Sem o parâmetro, o league herda os escopos do token
     * anterior, que é o comportamento correto para uma renovação.
     *
     * @return array<string, mixed>
     */
    private function issueFromRefreshToken(string $refreshToken): array
    {
        $psrRequest = $this->tokenRequest([
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
        ]);

        try {
            $response = app(AccessTokenController::class)->issueToken($psrRequest, new Psr7Response);
        } catch (OAuthServerException) {
            $this->throwInvalidCredentials();
        }

        $data = json_decode($response->getContent(), true);

        if ($response->getStatusCode() !== 200) {
            $this->throwInvalidCredentials();
        }

        return $this->appendRefreshTokenExpiration($data);
    }

    /**
     * Requisição ao endpoint de token do Passport, com as credenciais do cliente
     * proxy já aplicadas — os três grants em uso só diferem no resto do corpo.
     *
     * @param  array<string, string>  $params
     */
    private function tokenRequest(array $params): Psr7Request
    {
        return (new Psr7Request('POST', self::TOKEN_ENDPOINT))
            ->withParsedBody([
                ...$params,
                'client_id' => config('services.passport.proxy_client_id'),
                'client_secret' => config('services.passport.proxy_client_secret'),
            ]);
    }

    /**
     * O id da linha em `oauth_access_tokens` é o `jti` do JWT — o corpo do token é público,
     * então lê-lo não exige a chave de assinatura.
     */
    private function accessTokenIdOf(string $accessToken): string
    {
        $claims = json_decode(
            base64_decode(strtr(explode('.', $accessToken)[1], '-_', '+/'), true),
            true,
        );

        return $claims['jti'];
    }

    private function cleanUpOAuthArtifacts(): void
    {
        $lock = Cache::lock(self::PURGE_LOCK_KEY, $this->purgeIntervalSeconds());

        if (! $lock->get()) {
            return;
        }

        $pruneFailed = $this->attempt(
            fn () => $this->rotations->pruneRotatedBefore(now()->sub(Passport::refreshTokensExpireIn())),
            'Falha ao podar as rotações de refresh token.',
        );

        $purgeFailed = $this->attempt(
            fn () => $this->tokens->purgeExpiredBefore(now()->subHours($this->purgeRetentionHours())),
            'Falha ao expurgar os tokens vencidos do OAuth.',
        );

        if ($pruneFailed || $purgeFailed) {
            $this->backOffCleanUp($lock);
        }

        $this->attempt(
            fn () => $pruneFailed || $purgeFailed
                ? $this->cleanupSignal->recordFailure()
                : $this->cleanupSignal->recordSuccess(),
            'Falha ao registrar o sinal de faxina do OAuth.',
        );
    }

    private function attempt(callable $cleanUp, string $failureMessage): bool
    {
        try {
            $cleanUp();

            return false;
        } catch (Throwable $e) {
            Log::warning($failureMessage, ['exception' => $e]);

            return true;
        }
    }

    private function backOffCleanUp(Lock $lock): void
    {
        try {
            $lock->release();

            Cache::lock(self::PURGE_LOCK_KEY, $this->cleanUpBackoffSeconds())->get();
        } catch (Throwable $e) {
            Log::warning('Falha ao encurtar a trava da faxina do OAuth.', ['exception' => $e]);
        }
    }

    private function purgeIntervalSeconds(): int
    {
        return max(1, (int) config('auth.oauth_purge.min_interval_minutes')) * 60;
    }

    private function cleanUpBackoffSeconds(): int
    {
        $backoff = max(1, (int) config('auth.oauth_purge.failure_backoff_minutes')) * 60;

        return min($backoff, $this->purgeIntervalSeconds());
    }

    private function purgeRetentionHours(): int
    {
        return max(0, (int) config('auth.oauth_purge.retention_hours'));
    }

    private function graceSeconds(): int
    {
        return (int) config('auth.refresh_grace_seconds');
    }

    private function throwInvalidCredentials(): never
    {
        throw new HttpResponseException(
            response()->json([
                'error' => true,
                'code' => 'INVALID_CREDENTIALS',
                'message' => 'As credenciais fornecidas estão incorretas.',
            ], 401)
        );
    }

    /**
     * O OAuth não devolve a validade do refresh token, então ela é derivada do Passport, que é
     * onde o prazo está configurado (`AppServiceProvider::boot`). O intervalo guardado lá nasce
     * de um `diff` e vem com fração de segundo, daí o arredondamento.
     */
    private function appendRefreshTokenExpiration(array $tokenData): array
    {
        $now = now();

        $tokenData['refresh_token_expires_in'] = (int) round(
            $now->diffInSeconds($now->copy()->add(Passport::refreshTokensExpireIn()), false)
        );

        return $tokenData;
    }
}
