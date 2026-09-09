<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const CREDENTIAL_THROTTLE_REFRESH_SESSION_PER_MINUTE = 5;

const CREDENTIAL_THROTTLE_REFRESH_IP_PER_MINUTE = 30;

const CREDENTIAL_THROTTLE_EXCHANGE_TOKEN_PER_HOUR = 5;

const CREDENTIAL_THROTTLE_EXCHANGE_IP_PER_MINUTE = 20;

const CREDENTIAL_THROTTLE_EXCHANGE_IP_PER_HOUR = 100;

/**
 * @param  array<string, mixed>  $payload
 */
function credentialThrottleRequest(string $url, string $ip, array $payload): TestResponse
{
    return test()
        ->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson($url, $payload);
}

function credentialThrottleRefresh(string $ip, ?string $refreshToken): TestResponse
{
    return credentialThrottleRequest(
        '/api/v1/auth/refresh',
        $ip,
        $refreshToken === null ? [] : ['refresh_token' => $refreshToken],
    );
}

function credentialThrottleExchange(string $ip, ?string $token): TestResponse
{
    return credentialThrottleRequest(
        '/api/v1/auth/reset-password',
        $ip,
        $token === null ? [] : ['token' => $token],
    );
}

beforeEach(function (): void {
    config([
        'auth.credential_throttle.refresh_per_session_minute' => CREDENTIAL_THROTTLE_REFRESH_SESSION_PER_MINUTE,
        'auth.credential_throttle.refresh_per_ip_minute' => CREDENTIAL_THROTTLE_REFRESH_IP_PER_MINUTE,
        'auth.credential_throttle.exchange_per_token_hour' => CREDENTIAL_THROTTLE_EXCHANGE_TOKEN_PER_HOUR,
        'auth.credential_throttle.exchange_per_ip_minute' => CREDENTIAL_THROTTLE_EXCHANGE_IP_PER_MINUTE,
        'auth.credential_throttle.exchange_per_ip_hour' => CREDENTIAL_THROTTLE_EXCHANGE_IP_PER_HOUR,
    ]);

    $this->clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
});

it('barra a renovação pelo resumo do refresh token antes do piso por IP, e um token diferente abre outro balde', function (): void {
    $ip = '203.0.113.10';
    $token = 'refresh-token-a';

    foreach (range(1, CREDENTIAL_THROTTLE_REFRESH_SESSION_PER_MINUTE) as $_) {
        credentialThrottleRefresh($ip, $token)->assertUnauthorized();
    }

    $response = credentialThrottleRefresh($ip, $token)->assertStatus(429);

    expect($response->json())->toBe([
        'error' => true,
        'code' => 'TOO_MANY_REQUESTS',
        'message' => 'Muitas tentativas. Aguarde alguns instantes e tente de novo.',
    ]);
    expect((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0);

    credentialThrottleRefresh($ip, 'refresh-token-b')->assertUnauthorized();
});

it('barra a renovação pelo piso de IP quando os refresh tokens variam a cada tentativa', function (): void {
    $ip = '203.0.113.11';

    foreach (range(1, CREDENTIAL_THROTTLE_REFRESH_IP_PER_MINUTE) as $i) {
        credentialThrottleRefresh($ip, "refresh-token-ip-{$i}")->assertUnauthorized();
    }

    credentialThrottleRefresh($ip, 'refresh-token-ip-overflow')->assertStatus(429);
});

it('não quebra o limitador de renovação quando o corpo não traz refresh_token, e ainda assim aplica o piso por IP', function (): void {
    $ip = '203.0.113.12';

    foreach (range(1, CREDENTIAL_THROTTLE_REFRESH_IP_PER_MINUTE) as $_) {
        credentialThrottleRefresh($ip, null)->assertUnprocessable();
    }

    credentialThrottleRefresh($ip, null)->assertStatus(429);
});

it('barra a troca de credencial pelo resumo do token antes do piso por IP, e um token diferente abre outro balde', function (): void {
    $ip = '203.0.113.20';
    $token = 'exchange-token-a';

    foreach (range(1, CREDENTIAL_THROTTLE_EXCHANGE_TOKEN_PER_HOUR) as $_) {
        credentialThrottleExchange($ip, $token)->assertUnprocessable();
    }

    credentialThrottleExchange($ip, $token)->assertStatus(429);

    credentialThrottleExchange($ip, 'exchange-token-b')->assertUnprocessable();
});

it('barra a troca de credencial pelo piso de IP quando os tokens variam a cada tentativa', function (): void {
    $ip = '203.0.113.21';

    foreach (range(1, CREDENTIAL_THROTTLE_EXCHANGE_IP_PER_MINUTE) as $i) {
        credentialThrottleExchange($ip, "exchange-token-ip-{$i}")->assertUnprocessable();
    }

    credentialThrottleExchange($ip, 'exchange-token-ip-overflow')->assertStatus(429);
});

it('não quebra o limitador de troca de credencial quando o corpo não traz token, e ainda assim aplica o piso por IP', function (): void {
    $ip = '203.0.113.22';

    foreach (range(1, CREDENTIAL_THROTTLE_EXCHANGE_IP_PER_MINUTE) as $_) {
        credentialThrottleExchange($ip, null)->assertUnprocessable();
    }

    credentialThrottleExchange($ip, null)->assertStatus(429);
});

it('compartilha o mesmo piso de IP entre as rotas do grupo credential-exchange', function (): void {
    $ip = '203.0.113.31';

    foreach (range(1, CREDENTIAL_THROTTLE_EXCHANGE_IP_PER_MINUTE) as $i) {
        credentialThrottleExchange($ip, "shared-token-{$i}");
    }

    credentialThrottleRequest('/api/v1/auth/set-password', $ip, [
        'token' => 'set-password-token',
    ])->assertStatus(429);
});

it('aplica o piso de IP do credential-exchange às rotas do Passport em oauth/*', function (): void {
    $ip = '203.0.113.40';

    foreach (range(1, CREDENTIAL_THROTTLE_EXCHANGE_IP_PER_MINUTE) as $i) {
        $response = credentialThrottleRequest('/oauth/token', $ip, [
            'grant_type' => 'password',
            'username' => "usuario-{$i}@example.com",
            'password' => 'qualquer',
        ]);

        expect($response->getStatusCode())->not->toBe(429);
    }

    credentialThrottleRequest('/oauth/token', $ip, [
        'grant_type' => 'password',
        'username' => 'usuario-overflow@example.com',
        'password' => 'qualquer',
    ])->assertStatus(429);
});
