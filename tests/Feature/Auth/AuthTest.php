<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Passport\Client as PassportClient;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

/**
 * O id da linha em `oauth_access_tokens` é o `jti` do JWT emitido — é por ele que
 * a revogação da sessão é verificada no banco.
 */
function authAccessTokenId(string $accessToken): string
{
    $payload = explode('.', $accessToken)[1];

    $decoded = json_decode(base64_decode(strtr($payload, '-_', '+/'), true), true);

    return $decoded['jti'];
}

/**
 * Faz um login de verdade e devolve o par de tokens emitido.
 *
 * @return array{access_token: string, refresh_token: string, access_token_id: string}
 */
function authLogin(object $test, string $email, string $password = 'Password123'): array
{
    $data = $test->postJson('/api/v1/auth/login', [
        'email' => $email,
        'password' => $password,
    ])->assertOk()->json('data');

    return [
        'access_token' => $data['access_token'],
        'refresh_token' => $data['refresh_token'],
        'access_token_id' => authAccessTokenId($data['access_token']),
    ];
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $client = PassportClient::forceCreate([
        'name' => 'Test Password Client',
        'secret' => null,
        'provider' => 'users',
        'redirect_uris' => [],
        'grant_types' => ['password', 'refresh_token'],
        'revoked' => false,
    ]);

    config(['services.passport.proxy_client_id' => $client->id]);
});

// ─── POST /api/v1/auth/login ──────────────────────────────────────────────────

it('POST /api/v1/auth/login retorna tokens para credenciais válidas', function (): void {
    User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => 'login@luxclin.com',
        'password' => 'password',
        'is_active' => true,
    ]);

    $this->postJson('/api/v1/auth/login', [
        'email' => 'login@luxclin.com',
        'password' => 'password',
    ])
        ->assertOk()
        ->assertJsonStructure(['data' => ['access_token', 'refresh_token', 'token_type']]);
});

it('POST /api/v1/auth/login retorna 401 para credenciais inválidas', function (): void {
    User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => 'login@luxclin.com',
        'password' => 'Password123',
        'is_active' => true,
    ]);

    $this->postJson('/api/v1/auth/login', [
        'email' => 'login@luxclin.com',
        'password' => 'wrong-password',
    ])->assertUnauthorized()->assertJsonPath('code', 'INVALID_CREDENTIALS');
});

it('POST /api/v1/auth/login retorna 401 para usuário inativo', function (): void {
    User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => 'inactive@luxclin.com',
        'password' => 'Password123',
        'is_active' => false,
    ]);

    $this->postJson('/api/v1/auth/login', [
        'email' => 'inactive@luxclin.com',
        'password' => 'Password123',
    ])->assertUnauthorized()->assertJsonPath('code', 'INVALID_CREDENTIALS');
});

// ─── POST /api/v1/auth/register ───────────────────────────────────────────────

it('POST /api/v1/auth/register cria usuário e retorna tokens', function (): void {
    $this->postJson('/api/v1/auth/register', [
        'name' => 'Novo Usuário',
        'email' => 'novo@luxclin.com',
        'password' => 'Password123',
        'password_confirmation' => 'Password123',
    ])
        ->assertCreated()
        ->assertJsonStructure(['data' => ['access_token', 'refresh_token', 'token_type']]);

    $this->assertDatabaseHas('users', ['email' => 'novo@luxclin.com']);
});

it('POST /api/v1/auth/register retorna 422 para e-mail duplicado', function (): void {
    User::factory()->create([
        'email' => 'existente@luxclin.com',
    ]);

    $this->postJson('/api/v1/auth/register', [
        'name' => 'Outro',
        'email' => 'existente@luxclin.com',
        'password' => 'password',
    ])->assertUnprocessable();
});

// ─── POST /api/v1/auth/refresh ────────────────────────────────────────────────

it('POST /api/v1/auth/refresh retorna novos tokens com refresh_token válido', function (): void {
    User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => 'refresh@luxclin.com',
        'password' => 'Password123',
        'is_active' => true,
    ]);

    $loginResponse = $this->postJson('/api/v1/auth/login', [
        'email' => 'refresh@luxclin.com',
        'password' => 'Password123',
    ])->assertOk();

    $refreshToken = $loginResponse->json('data.refresh_token');

    $this->postJson('/api/v1/auth/refresh', [
        'refresh_token' => $refreshToken,
    ])
        ->assertOk()
        ->assertJsonStructure(['data' => ['access_token', 'refresh_token']]);
});

it('POST /api/v1/auth/refresh retorna 401 para refresh_token inválido', function (): void {
    $this->postJson('/api/v1/auth/refresh', [
        'refresh_token' => 'token-invalido',
    ])->assertUnauthorized()->assertJsonPath('code', 'INVALID_CREDENTIALS');
});

// ─── POST /api/v1/auth/logout ─────────────────────────────────────────────────

/*
 * Os testes de logout autenticam com um token emitido de verdade, e não com
 * `Passport::actingAs`: o token falso do helper não tem linha em `oauth_access_tokens`,
 * então é incapaz de exercitar a revogação — passaria mesmo sem nada ser revogado.
 */

it('POST /api/v1/auth/logout confirma o encerramento da sessão', function (): void {
    User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => 'logout@luxclin.com',
        'password' => 'Password123',
        'is_active' => true,
    ]);

    $session = authLogin($this, 'logout@luxclin.com');

    $this->withToken($session['access_token'])
        ->postJson('/api/v1/auth/logout')
        ->assertOk()
        ->assertJsonPath('data.message', 'Sessão encerrada com sucesso.');
});

it('POST /api/v1/auth/logout revoga o access token e o refresh token da sessão', function (): void {
    User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => 'logout@luxclin.com',
        'password' => 'Password123',
        'is_active' => true,
    ]);

    $session = authLogin($this, 'logout@luxclin.com');

    $this->assertDatabaseHas('oauth_access_tokens', [
        'id' => $session['access_token_id'],
        'revoked' => false,
    ]);

    $this->withToken($session['access_token'])
        ->postJson('/api/v1/auth/logout')
        ->assertOk();

    $this->assertDatabaseHas('oauth_access_tokens', [
        'id' => $session['access_token_id'],
        'revoked' => true,
    ]);

    $this->assertDatabaseHas('oauth_refresh_tokens', [
        'access_token_id' => $session['access_token_id'],
        'revoked' => true,
    ]);
});

it('POST /api/v1/auth/refresh retorna 401 com o refresh token de uma sessão encerrada', function (): void {
    User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => 'logout@luxclin.com',
        'password' => 'Password123',
        'is_active' => true,
    ]);

    $session = authLogin($this, 'logout@luxclin.com');

    $this->withToken($session['access_token'])
        ->postJson('/api/v1/auth/logout')
        ->assertOk();

    $this->postJson('/api/v1/auth/refresh', [
        'refresh_token' => $session['refresh_token'],
    ])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'INVALID_CREDENTIALS');
});

it('POST /api/v1/auth/logout preserva as demais sessões do mesmo usuário', function (): void {
    User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => 'multi@luxclin.com',
        'password' => 'Password123',
        'is_active' => true,
    ]);

    $deviceA = authLogin($this, 'multi@luxclin.com');
    $deviceB = authLogin($this, 'multi@luxclin.com');

    $this->withToken($deviceA['access_token'])
        ->postJson('/api/v1/auth/logout')
        ->assertOk();

    $this->assertDatabaseHas('oauth_access_tokens', [
        'id' => $deviceB['access_token_id'],
        'revoked' => false,
    ]);

    $this->assertDatabaseHas('oauth_refresh_tokens', [
        'access_token_id' => $deviceB['access_token_id'],
        'revoked' => false,
    ]);

    $this->postJson('/api/v1/auth/refresh', [
        'refresh_token' => $deviceB['refresh_token'],
    ])->assertOk();
});

it('POST /api/v1/auth/logout revoga o par de tokens gerado pelo refresh', function (): void {
    User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => 'rotacao@luxclin.com',
        'password' => 'Password123',
        'is_active' => true,
    ]);

    $session = authLogin($this, 'rotacao@luxclin.com');

    $rotated = $this->postJson('/api/v1/auth/refresh', [
        'refresh_token' => $session['refresh_token'],
    ])->assertOk()->json('data');

    $rotatedAccessTokenId = authAccessTokenId($rotated['access_token']);

    expect($rotatedAccessTokenId)->not->toBe($session['access_token_id']);

    $this->withToken($rotated['access_token'])
        ->postJson('/api/v1/auth/logout')
        ->assertOk();

    $this->assertDatabaseHas('oauth_access_tokens', [
        'id' => $rotatedAccessTokenId,
        'revoked' => true,
    ]);

    $this->assertDatabaseHas('oauth_refresh_tokens', [
        'access_token_id' => $rotatedAccessTokenId,
        'revoked' => true,
    ]);
});

it('POST /api/v1/auth/logout retorna 401 quando repetido com o token já revogado', function (): void {
    User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => 'repetido@luxclin.com',
        'password' => 'Password123',
        'is_active' => true,
    ]);

    $session = authLogin($this, 'repetido@luxclin.com');

    $this->withToken($session['access_token'])
        ->postJson('/api/v1/auth/logout')
        ->assertOk();

    // O guard mantém em memória o usuário já resolvido; em produção cada requisição
    // nasce num processo novo, então o cache é descartado para simular a 2ª chamada.
    $this->app['auth']->forgetGuards();

    $this->withToken($session['access_token'])
        ->postJson('/api/v1/auth/logout')
        ->assertUnauthorized();
});

it('POST /api/v1/auth/logout retorna 401 sem autenticação', function (): void {
    $this->postJson('/api/v1/auth/logout')
        ->assertUnauthorized();
});

// ─── Validade anunciada do refresh token ──────────────────────────────────────

it('POST /api/v1/auth/login anuncia a validade de 7 dias do refresh token', function (): void {
    Carbon::setTestNow('2026-03-10 09:00:00');

    User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => 'validade@luxclin.com',
        'password' => 'Password123',
        'is_active' => true,
    ]);

    $this->postJson('/api/v1/auth/login', [
        'email' => 'validade@luxclin.com',
        'password' => 'Password123',
    ])
        ->assertOk()
        ->assertJsonPath('data.refresh_token_expires_in', 604800);
});

it('POST /api/v1/auth/register anuncia a validade de 7 dias do refresh token', function (): void {
    Carbon::setTestNow('2026-03-10 09:00:00');

    $this->postJson('/api/v1/auth/register', [
        'name' => 'Novo Usuário',
        'email' => 'validade-registro@luxclin.com',
        'password' => 'Password123',
        'password_confirmation' => 'Password123',
    ])
        ->assertCreated()
        ->assertJsonPath('data.refresh_token_expires_in', 604800);
});

it('POST /api/v1/auth/refresh anuncia a validade de 7 dias do refresh token', function (): void {
    Carbon::setTestNow('2026-03-10 09:00:00');

    User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => 'validade-refresh@luxclin.com',
        'password' => 'Password123',
        'is_active' => true,
    ]);

    $session = authLogin($this, 'validade-refresh@luxclin.com');

    $this->postJson('/api/v1/auth/refresh', [
        'refresh_token' => $session['refresh_token'],
    ])
        ->assertOk()
        ->assertJsonPath('data.refresh_token_expires_in', 604800);
});
