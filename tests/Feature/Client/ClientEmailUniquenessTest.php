<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

/** CPF válido reutilizado nos payloads de atualização deste arquivo. */
const CPF_OWNER = '529.982.247-25';

function makeClientForEmailTest(string $clinicId, array $attrs = []): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    $client = User::factory()->create(array_merge([
        'clinic_id' => $clinicId,
        'cpf' => '52998224725',
        'birth_date' => '1990-01-01',
        'phone' => '48999990000',
        'gender' => 'female',
        'is_active' => true,
    ], $attrs));

    $client->assignRole('client');

    return $client;
}

function clientUpdatePayload(array $attrs = []): array
{
    return array_merge([
        'full_name' => 'Maria Souza',
        'cpf' => CPF_OWNER,
        'birth_date' => '1990-01-01',
        'phone' => '48999990000',
        'gender' => 'female',
    ], $attrs);
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->admin = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->admin->assignRole('admin');
});

it('PUT /api/v1/clients/{id} permite salvar mantendo o próprio e-mail', function (): void {
    $client = makeClientForEmailTest($this->clinic->id, [
        'cpf' => '52998224725',
        'email' => 'proprio@email.com',
    ]);

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/clients/{$client->id}", clientUpdatePayload([
        'full_name' => 'Nome Atualizado',
        'email' => 'proprio@email.com',
    ]))
        ->assertOk()
        ->assertJsonPath('data.full_name', 'Nome Atualizado')
        ->assertJsonPath('data.email', 'proprio@email.com');
});

it('PUT /api/v1/clients/{id} retorna 422 para e-mail já usado em outra clínica', function (): void {
    $otherClinic = Clinic::factory()->create();
    makeClientForEmailTest($otherClinic->id, ['cpf' => '11144477735', 'email' => 'ocupado@email.com']);

    $client = makeClientForEmailTest($this->clinic->id, [
        'cpf' => '52998224725',
        'email' => 'meu@email.com',
    ]);

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/clients/{$client->id}", clientUpdatePayload(['email' => 'ocupado@email.com']))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('email', 'details');
});

it('PUT /api/v1/clients/{id} retorna 422 (não 500) para e-mail de cliente excluído', function (): void {
    $deleted = makeClientForEmailTest($this->clinic->id, [
        'cpf' => '11144477735',
        'email' => 'excluido@email.com',
    ]);
    $deleted->delete();

    $client = makeClientForEmailTest($this->clinic->id, [
        'cpf' => '52998224725',
        'email' => 'ativo@email.com',
    ]);

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/clients/{$client->id}", clientUpdatePayload(['email' => 'excluido@email.com']))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('email', 'details');
});
