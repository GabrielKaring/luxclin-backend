<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use App\Services\Mail\Contracts\MxResolverInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    PassportProxyClient::configure();
});

// ─── POST /api/v1/portal/register ────────────────────────────────────────────

it('POST /api/v1/portal/register cria novo cliente e retorna tokens', function (): void {
    $this->postJson('/api/v1/portal/register', [
        'name' => 'Maria Paciente',
        'email' => 'maria@email.com',
        'password' => 'Senha@2026',
        'password_confirmation' => 'Senha@2026',
        'cpf' => '123.456.789-00',
        'phone' => '(48) 99999-0001',
        'clinic_id' => $this->clinic->id,
    ])
        ->assertCreated()
        ->assertJsonStructure(['data' => ['access_token', 'refresh_token', 'user']]);

    $this->assertDatabaseHas('users', [
        'email' => 'maria@email.com',
        'cpf' => '123.456.789-00',
        'clinic_id' => $this->clinic->id,
    ]);
});

it('POST /api/v1/portal/register recusa e-mail cujo domínio não publica servidor de e-mail, sem criar o cliente', function (): void {
    app(MxResolverInterface::class)->withoutMx('semmx.app.br');

    $this->postJson('/api/v1/portal/register', [
        'name' => 'Sem Entrega',
        'email' => 'paciente@semmx.app.br',
        'password' => 'Senha@2026',
        'password_confirmation' => 'Senha@2026',
        'cpf' => '321.654.987-00',
        'phone' => '(48) 99999-0009',
        'clinic_id' => $this->clinic->id,
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR');

    expect(User::where('email', 'paciente@semmx.app.br')->exists())->toBeFalse();
});

it('POST /api/v1/portal/register atribui role client ao novo usuário', function (): void {
    $this->postJson('/api/v1/portal/register', [
        'name' => 'Carlos Paciente',
        'email' => 'carlos@email.com',
        'password' => 'Senha@2026',
        'password_confirmation' => 'Senha@2026',
        'cpf' => '111.222.333-44',
        'phone' => '(48) 99999-0002',
        'clinic_id' => $this->clinic->id,
    ])->assertCreated();

    $user = User::where('email', 'carlos@email.com')->first();

    expect($user->hasRole('client'))->toBeTrue();
});

it('POST /api/v1/portal/register atualiza email e telefone de CPF já cadastrado', function (): void {
    $existing = User::factory()->create([
        'name' => 'Existente',
        'cpf' => '999.888.777-66',
        'clinic_id' => $this->clinic->id,
        'email' => 'antigo@email.com',
    ]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    $existing->assignRole('client');

    $this->postJson('/api/v1/portal/register', [
        'name' => 'Existente',
        'email' => 'novo@email.com',
        'password' => 'Senha@2026',
        'password_confirmation' => 'Senha@2026',
        'cpf' => '999.888.777-66',
        'phone' => '(48) 98888-0002',
        'clinic_id' => $this->clinic->id,
    ])->assertCreated();

    $this->assertDatabaseHas('users', [
        'id' => $existing->id,
        'email' => 'novo@email.com',
        'phone' => '(48) 98888-0002',
    ]);
});

it('POST /api/v1/portal/register retorna 422 para clinic_id inexistente', function (): void {
    $this->postJson('/api/v1/portal/register', [
        'name' => 'Paciente',
        'email' => 'paciente@email.com',
        'password' => 'Senha@2026',
        'password_confirmation' => 'Senha@2026',
        'cpf' => '000.000.000-00',
        'clinic_id' => '00000000-0000-0000-0000-000000000000',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('clinic_id', 'details');
});

it('POST /api/v1/portal/register retorna 422 para clinic_id de clínica removida', function (): void {
    $deletedClinic = Clinic::factory()->create();
    $deletedClinic->delete();

    $this->postJson('/api/v1/portal/register', [
        'name' => 'Paciente Órfão',
        'email' => 'orfao@email.com',
        'password' => 'Senha@2026',
        'password_confirmation' => 'Senha@2026',
        'cpf' => '321.654.987-00',
        'clinic_id' => $deletedClinic->id,
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('clinic_id', 'details');

    $this->assertDatabaseMissing('users', ['email' => 'orfao@email.com']);
});

it('POST /api/v1/portal/register retorna 422 para clinic_id malformado', function (): void {
    $this->postJson('/api/v1/portal/register', [
        'name' => 'Paciente',
        'email' => 'malformado@email.com',
        'password' => 'Senha@2026',
        'password_confirmation' => 'Senha@2026',
        'cpf' => '741.852.963-00',
        'clinic_id' => 'nao-e-um-uuid',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('clinic_id', 'details');
});

it('POST /api/v1/portal/register retorna 422 para e-mail duplicado', function (): void {
    User::factory()->create(['email' => 'duplicado@email.com']);

    $this->postJson('/api/v1/portal/register', [
        'name' => 'Outro',
        'email' => 'duplicado@email.com',
        'password' => 'Senha@2026',
        'password_confirmation' => 'Senha@2026',
        'cpf' => '555.444.333-22',
        'phone' => '(48) 99999-0003',
        'clinic_id' => $this->clinic->id,
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('email', 'details');
});
