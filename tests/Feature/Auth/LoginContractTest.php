<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

const LOGIN_CONTRACT_PASSWORD = 'Password123';

function loginContractAttempt(array $payload)
{
    return test()->postJson('/api/v1/auth/login', $payload);
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    PassportProxyClient::configure();
});

// ─── Recusa por validação do corpo do login ───────────────────────────────────

it('recusa o login sem credenciais apontando os dois campos que faltam', function (): void {
    loginContractAttempt([])
        ->assertUnprocessable()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors(['email', 'password'], 'details');
});

it('descreve em português o campo obrigatório que faltou no login', function (): void {
    loginContractAttempt([])
        ->assertUnprocessable()
        ->assertJsonPath('details.email.0', 'O e-mail é obrigatório.')
        ->assertJsonPath('details.password.0', 'A senha é obrigatória.');
});

it('aponta só a senha quando o login traz e-mail mas não traz senha', function (): void {
    loginContractAttempt(['email' => 'alguem@luxclin.app.br'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('password', 'details')
        ->assertJsonMissingValidationErrors('email', 'details');
});

it('recusa por validação, e não como credencial inválida, o e-mail malformado', function (): void {
    loginContractAttempt([
        'email' => 'nao-e-um-email',
        'password' => LOGIN_CONTRACT_PASSWORD,
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('details.email.0', 'Informe um e-mail válido.');
});

// ─── Validade anunciada do access token ───────────────────────────────────────

it('anuncia no login a validade de 1 hora do access token', function (): void {
    User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => 'validade-access@luxclin.app.br',
        'password' => LOGIN_CONTRACT_PASSWORD,
        'is_active' => true,
    ]);

    $data = loginContractAttempt([
        'email' => 'validade-access@luxclin.app.br',
        'password' => LOGIN_CONTRACT_PASSWORD,
    ])
        ->assertOk()
        ->assertJsonPath('data.token_type', 'Bearer')
        ->json('data');

    expect($data['expires_in'])
        ->toBeGreaterThanOrEqual(3599)
        ->toBeLessThanOrEqual(3600);
});
