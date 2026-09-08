<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Password;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->user = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => 'convidado@luxclin.app.br',
        'email_verified_at' => null,
    ]);
});

// ─── POST /api/v1/auth/set-password ───────────────────────────────────────────

it('POST /api/v1/auth/set-password define senha com token válido', function (): void {
    $token = Password::broker('invites')->createToken($this->user);

    $this->postJson('/api/v1/auth/set-password', [
        'token' => $token,
        'email' => 'convidado@luxclin.app.br',
        'password' => 'novaSenha@2026',
        'password_confirmation' => 'novaSenha@2026',
    ])
        ->assertOk()
        ->assertJsonPath('message', 'Senha definida com sucesso.');

    $this->assertNotNull($this->user->fresh()->email_verified_at);
});

it('POST /api/v1/auth/set-password retorna 422 para token inválido', function (): void {
    $this->postJson('/api/v1/auth/set-password', [
        'token' => 'token-invalido',
        'email' => 'convidado@luxclin.app.br',
        'password' => 'novaSenha@2026',
        'password_confirmation' => 'novaSenha@2026',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('token', 'details');
});

it('POST /api/v1/auth/set-password retorna 422 para campos ausentes', function (): void {
    $this->postJson('/api/v1/auth/set-password', [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['token', 'email', 'password'], 'details');
});

it('POST /api/v1/auth/set-password retorna 422 quando senhas não conferem', function (): void {
    $token = Password::broker('invites')->createToken($this->user);

    $this->postJson('/api/v1/auth/set-password', [
        'token' => $token,
        'email' => 'convidado@luxclin.app.br',
        'password' => 'novaSenha@2026',
        'password_confirmation' => 'senhaErrada',
    ])->assertUnprocessable();
});
