<?php

declare(strict_types=1);

namespace App\Services\Auth;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class AuthService
{
    private string $tokenUrl;

    public function __construct()
    {
        $this->tokenUrl = config('app.url').'/oauth/token';
    }

    /**
     * Realiza login via Passport Password Grant Proxy.
     *
     * O frontend nunca acessa /oauth/token diretamente.
     * O client_secret é injetado pelo backend via variável de ambiente.
     *
     * @throws ValidationException Quando credenciais são inválidas
     */
    public function login(string $email, string $password): array
    {
        $response = Http::asForm()->post($this->tokenUrl, [
            'grant_type' => 'password',
            'client_id' => config('services.passport.proxy_client_id'),
            'client_secret' => config('services.passport.proxy_client_secret'),
            'username' => $email,
            'password' => $password,
            'scope' => '*',
        ]);

        if ($response->failed()) {
            $this->handlePassportError($response);
        }

        return $this->appendRefreshTokenExpiration($response->json());
    }

    /**
     * Renova o access token usando o refresh token.
     *
     * @throws ValidationException Quando o refresh token é inválido
     */
    public function refresh(string $refreshToken): array
    {
        $response = Http::asForm()->post($this->tokenUrl, [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => config('services.passport.proxy_client_id'),
            'client_secret' => config('services.passport.proxy_client_secret'),
            'scope' => '*',
        ]);

        if ($response->failed()) {
            $this->handlePassportError($response);
        }

        return $this->appendRefreshTokenExpiration($response->json());
    }

    /**
     * Traduz erros do Passport para ValidationException legível.
     *
     * @throws ValidationException
     */
    private function handlePassportError(Response $response): never
    {
        $body = $response->json();
        $hint = $body['hint'] ?? '';

        if (str_contains($hint, 'credentials') || ($body['error'] ?? '') === 'invalid_credentials') {
            throw ValidationException::withMessages([
                'email' => ['As credenciais fornecidas estão incorretas.'],
            ]);
        }

        throw ValidationException::withMessages([
            'email' => ['Não foi possível processar a autenticação. Tente novamente.'],
        ]);
    }

    /**
     * Adiciona a data de expiração do refresh token à resposta.
     */
    private function appendRefreshTokenExpiration(array $tokenData): array
    {
        $tokenData['refresh_token_expires_in'] = config('passport.refresh_tokens_expire_in', 30) * 86400;

        return $tokenData;
    }
}
