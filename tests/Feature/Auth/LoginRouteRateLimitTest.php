<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

const ROUTE_LIMIT_URL = '/api/v1/auth/login';

const ROUTE_LIMIT_PASSWORD = 'Password123';

const ROUTE_LIMIT_PER_IP = 60;

const ROUTE_LIMIT_PER_EMAIL = 30;

/**
 * @param  array<string, mixed>  $payload
 */
function loginFrom(string $ip, array $payload): TestResponse
{
    return test()
        ->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson(ROUTE_LIMIT_URL, $payload);
}

function loginWithoutEmail(string $ip): TestResponse
{
    return loginFrom($ip, ['password' => ROUTE_LIMIT_PASSWORD]);
}

function disableAccountWait(): void
{
    config(['auth.login_throttle.max_attempts' => 100_000]);
}

function routeLimitUser(string $email): User
{
    return User::factory()->create([
        'clinic_id' => test()->clinic->id,
        'email' => $email,
        'password' => ROUTE_LIMIT_PASSWORD,
        'is_active' => true,
    ]);
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    PassportProxyClient::configure();
});

// ─── Teto bruto por origem ────────────────────────────────────────────────────

it('deixa passar as requisições da origem até o teto por minuto', function (): void {
    foreach (range(1, ROUTE_LIMIT_PER_IP) as $_) {
        loginWithoutEmail('203.0.113.1')->assertUnprocessable();
    }
});

it('recusa com 429 a requisição que passa do teto da origem', function (): void {
    foreach (range(1, ROUTE_LIMIT_PER_IP) as $_) {
        loginWithoutEmail('203.0.113.1');
    }

    loginWithoutEmail('203.0.113.1')
        ->assertStatus(429)
        ->assertJsonPath('code', 'TOO_MANY_REQUESTS');
});

it('responde ao teto da origem no formato padronizado de erro', function (): void {
    foreach (range(1, ROUTE_LIMIT_PER_IP) as $_) {
        loginWithoutEmail('203.0.113.1');
    }

    $response = loginWithoutEmail('203.0.113.1')->assertStatus(429);

    expect($response->json())->toBe([
        'error' => true,
        'code' => 'TOO_MANY_REQUESTS',
        'message' => 'Muitas tentativas. Aguarde alguns instantes e tente de novo.',
    ]);
});

it('informa no Retry-After quantos segundos faltam para a origem voltar a ser aceita', function (): void {
    foreach (range(1, ROUTE_LIMIT_PER_IP) as $_) {
        loginWithoutEmail('203.0.113.1');
    }

    $response = loginWithoutEmail('203.0.113.1')->assertStatus(429);

    expect((int) $response->headers->get('Retry-After'))
        ->toBeGreaterThan(0)
        ->toBeLessThanOrEqual(60);
});

// ─── Isolamento entre origens ─────────────────────────────────────────────────

it('não gasta o teto de uma origem com as requisições de outra', function (): void {
    foreach (range(1, ROUTE_LIMIT_PER_IP + 1) as $_) {
        loginWithoutEmail('203.0.113.1');
    }

    loginWithoutEmail('198.51.100.7')->assertUnprocessable();
});

it('ainda autentica credenciais válidas vindas de origem diferente da que estourou o teto', function (): void {
    routeLimitUser('ana@luxclin.app.br');

    foreach (range(1, ROUTE_LIMIT_PER_IP + 1) as $_) {
        loginWithoutEmail('203.0.113.1');
    }

    loginFrom('198.51.100.7', [
        'email' => 'ana@luxclin.app.br',
        'password' => ROUTE_LIMIT_PASSWORD,
    ])->assertOk()->assertJsonStructure(['data' => ['access_token', 'refresh_token']]);
});

// ─── Teto bruto por e-mail alvo ───────────────────────────────────────────────

it('deixa passar as tentativas contra o mesmo e-mail até o teto, mesmo espalhadas por origens diferentes', function (): void {
    disableAccountWait();

    foreach (range(1, ROUTE_LIMIT_PER_EMAIL) as $i) {
        loginFrom("203.0.113.{$i}", [
            'email' => 'alvo@luxclin.app.br',
            'password' => 'SenhaErrada123',
        ])->assertUnauthorized();
    }
});

it('recusa com 429 a tentativa que passa do teto do e-mail alvo, ainda que venha de origem nova', function (): void {
    disableAccountWait();

    foreach (range(1, ROUTE_LIMIT_PER_EMAIL) as $i) {
        loginFrom("203.0.113.{$i}", [
            'email' => 'alvo@luxclin.app.br',
            'password' => 'SenhaErrada123',
        ]);
    }

    loginFrom('198.51.100.7', [
        'email' => 'alvo@luxclin.app.br',
        'password' => 'SenhaErrada123',
    ])
        ->assertStatus(429)
        ->assertJsonPath('code', 'TOO_MANY_REQUESTS');
});

it('conta no mesmo teto as tentativas que escrevem o e-mail alvo com outra caixa', function (): void {
    disableAccountWait();

    foreach (range(1, ROUTE_LIMIT_PER_EMAIL) as $i) {
        loginFrom("203.0.113.{$i}", [
            'email' => $i % 2 === 0 ? 'ALVO@Luxclin.APP.BR' : 'alvo@luxclin.app.br',
            'password' => 'SenhaErrada123',
        ]);
    }

    loginFrom('198.51.100.7', [
        'email' => 'AlVo@LuxClin.app.br',
        'password' => 'SenhaErrada123',
    ])
        ->assertStatus(429)
        ->assertJsonPath('code', 'TOO_MANY_REQUESTS');
});

it('não gasta o teto de um e-mail alvo com as tentativas contra outro', function (): void {
    disableAccountWait();
    routeLimitUser('ana@luxclin.app.br');

    foreach (range(1, ROUTE_LIMIT_PER_EMAIL + 1) as $i) {
        loginFrom("203.0.113.{$i}", [
            'email' => 'alvo@luxclin.app.br',
            'password' => 'SenhaErrada123',
        ]);
    }

    loginFrom('198.51.100.7', [
        'email' => 'ana@luxclin.app.br',
        'password' => ROUTE_LIMIT_PASSWORD,
    ])->assertOk();
});

// ─── Requisição sem e-mail no corpo ───────────────────────────────────────────

it('não junta num teto só as requisições sem e-mail vindas de origens diferentes', function (): void {
    foreach (range(1, ROUTE_LIMIT_PER_EMAIL + 10) as $i) {
        loginWithoutEmail("203.0.113.{$i}")
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR');
    }
});

it('ainda autentica credenciais válidas depois de muitas requisições sem e-mail', function (): void {
    routeLimitUser('ana@luxclin.app.br');

    foreach (range(1, ROUTE_LIMIT_PER_EMAIL + 10) as $i) {
        loginWithoutEmail("203.0.113.{$i}");
    }

    loginFrom('198.51.100.7', [
        'email' => 'ana@luxclin.app.br',
        'password' => ROUTE_LIMIT_PASSWORD,
    ])->assertOk();
});

it('recusa por validação, e não com erro de servidor, o e-mail enviado como lista', function (): void {
    loginFrom('203.0.113.1', [
        'email' => ['ana@luxclin.app.br'],
        'password' => ROUTE_LIMIT_PASSWORD,
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR');
});

it('não deixa o e-mail enviado como lista gastar o teto de um e-mail real', function (): void {
    routeLimitUser('ana@luxclin.app.br');

    foreach (range(1, ROUTE_LIMIT_PER_EMAIL + 10) as $i) {
        loginFrom("203.0.113.{$i}", [
            'email' => ['ana@luxclin.app.br'],
            'password' => ROUTE_LIMIT_PASSWORD,
        ])->assertUnprocessable();
    }

    loginFrom('198.51.100.7', [
        'email' => 'ana@luxclin.app.br',
        'password' => ROUTE_LIMIT_PASSWORD,
    ])->assertOk();
});
