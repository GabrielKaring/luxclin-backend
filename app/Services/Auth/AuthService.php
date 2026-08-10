<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Repositories\Contracts\TokenRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use GuzzleHttp\Psr7\Response as Psr7Response;
use GuzzleHttp\Psr7\ServerRequest as Psr7Request;
use Illuminate\Http\Exceptions\HttpResponseException;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Exceptions\OAuthServerException;
use Laravel\Passport\Http\Controllers\AccessTokenController;
use Laravel\Passport\Passport;

class AuthService
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly TokenRepositoryInterface $tokens,
    ) {}

    public function register(string $name, string $email, string $password): array
    {
        $this->users->create([
            'name' => $name,
            'email' => $email,
            'password' => $password,
        ]);

        return $this->login($email, $password);
    }

    public function login(string $email, string $password): array
    {
        $psrRequest = (new Psr7Request('POST', '/oauth/token'))
            ->withParsedBody([
                'grant_type' => 'password',
                'client_id' => config('services.passport.proxy_client_id'),
                'client_secret' => config('services.passport.proxy_client_secret'),
                'username' => $email,
                'password' => $password,
                'scope' => '*',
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

    public function refresh(string $refreshToken): array
    {
        $psrRequest = (new Psr7Request('POST', '/oauth/token'))
            ->withParsedBody([
                'grant_type' => 'refresh_token',
                'refresh_token' => $refreshToken,
                'client_id' => config('services.passport.proxy_client_id'),
                'client_secret' => config('services.passport.proxy_client_secret'),
                'scope' => '*',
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
