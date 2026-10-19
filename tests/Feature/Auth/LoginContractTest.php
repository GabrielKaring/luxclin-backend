<?php

declare(strict_types=1);

use App\Models\Clinic;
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

it('recusa o login sem credenciais apontando em português os dois campos que faltam', function (): void {
    loginContractAttempt([])
        ->assertUnprocessable()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors(['email', 'password'], 'details')
        ->assertJsonPath('details.email.0', 'O e-mail é obrigatório.')
        ->assertJsonPath('details.password.0', 'A senha é obrigatória.');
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
