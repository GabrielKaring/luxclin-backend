<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Client as PassportClient;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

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

it('POST /api/v1/auth/logout revoga o token do usuário autenticado', function (): void {
    $user = User::factory()->create(['clinic_id' => $this->clinic->id]);

    Passport::actingAs($user);

    $this->postJson('/api/v1/auth/logout')
        ->assertOk()
        ->assertJsonPath('data.message', 'Sessão encerrada com sucesso.');
});

it('POST /api/v1/auth/logout retorna 401 sem autenticação', function (): void {
    $this->postJson('/api/v1/auth/logout')
        ->assertUnauthorized();
});
