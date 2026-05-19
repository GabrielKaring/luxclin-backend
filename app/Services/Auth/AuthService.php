<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use GuzzleHttp\Psr7\Response as Psr7Response;
use GuzzleHttp\Psr7\ServerRequest as Psr7Request;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\Http\Controllers\AccessTokenController;

class AuthService
{
    public function register(string $name, string $email, string $password): array
    {
        User::create([
            'name' => $name,
            'email' => $email,
            'password' => $password,
        ]);

        return $this->login($email, $password);
    }

    /**
     * Realiza login via Passport Password Grant sem chamada HTTP interna.
     *
     * Chama o AccessTokenController diretamente via PSR-7 para evitar
     * problemas de resolução de hostname em ambientes Docker/Sail.
     *
     * @throws ValidationException
     */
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

        $response = app(AccessTokenController::class)->issueToken($psrRequest, new Psr7Response());
        $data = json_decode($response->getContent(), true);

        if ($response->getStatusCode() !== 200) {
            $this->handleTokenError($data);
        }

        return $this->appendRefreshTokenExpiration($data);
    }

    /**
     * Renova o access token usando o refresh token.
     *
     * @throws ValidationException
     */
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

        $response = app(AccessTokenController::class)->issueToken($psrRequest, new Psr7Response());
        $data = json_decode($response->getContent(), true);

        if ($response->getStatusCode() !== 200) {
            $this->handleTokenError($data);
        }

        return $this->appendRefreshTokenExpiration($data);
    }

    private function handleTokenError(array $body): never
    {
        $hint = $body['hint'] ?? '';
        $error = $body['error'] ?? '';

        if (str_contains($hint, 'credentials') || $error === 'invalid_credentials') {
            throw ValidationException::withMessages([
                'email' => ['As credenciais fornecidas estão incorretas.'],
            ]);
        }

        throw ValidationException::withMessages([
            'email' => ['Não foi possível processar a autenticação. Tente novamente.'],
        ]);
    }

    private function appendRefreshTokenExpiration(array $tokenData): array
    {
        $tokenData['refresh_token_expires_in'] = config('passport.refresh_tokens_expire_in', 30) * 86400;

        return $tokenData;
    }
}
