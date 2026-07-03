<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Repositories\Contracts\UserRepositoryInterface;
use GuzzleHttp\Psr7\Response as Psr7Response;
use GuzzleHttp\Psr7\ServerRequest as Psr7Request;
use Illuminate\Http\Exceptions\HttpResponseException;
use Laravel\Passport\Exceptions\OAuthServerException;
use Laravel\Passport\Http\Controllers\AccessTokenController;

class AuthService
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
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

    private function appendRefreshTokenExpiration(array $tokenData): array
    {
        $tokenData['refresh_token_expires_in'] = config('passport.refresh_tokens_expire_in', 30) * 86400;

        return $tokenData;
    }
}
