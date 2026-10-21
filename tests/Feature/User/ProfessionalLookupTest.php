<?php

declare(strict_types=1);

use App\Enums\ClinicRole;
use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

function professionalLookupUser(Clinic $clinic, string $role, array $attributes = []): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create([...$attributes, 'clinic_id' => $clinic->id]);
    $user->assignRole($role);

    return $user;
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();
    $this->admin = professionalLookupUser($this->clinic, 'admin', ['is_active' => true]);
});

describe('GET /api/v1/professionals', function (): void {
    it('lista só profissionais e owners da clínica, ordenados por nome', function (): void {
        $bruna = User::factory()->professional($this->clinic)->create(['name' => 'Bruna Souza']);
        $ana = User::factory()->professional($this->clinic)->create(['name' => 'Ana Lima']);
        $owner = User::factory()->professional($this->clinic, ClinicRole::Owner)->create(['name' => 'Beatriz Dona']);

        professionalLookupUser($this->clinic, 'admin', ['name' => 'Admin Oculto']);
        professionalLookupUser($this->clinic, 'receptionist', ['name' => 'Recepção Oculta']);
        professionalLookupUser($this->clinic, 'client', ['name' => 'Cliente Oculto']);

        Passport::actingAs($this->admin);

        $data = $this->getJson('/api/v1/professionals')->assertOk()->json('data');

        expect(array_map(fn (array $item): array => [$item['id'], $item['name']], $data))->toBe([
            [$ana->id, 'Ana Lima'],
            [$owner->id, 'Beatriz Dona'],
            [$bruna->id, 'Bruna Souza'],
        ]);
    });

    it('inclui quem atende mesmo inativo, para o financeiro resolver o nome de quem atendeu no passado', function (string $role): void {
        $desativado = User::factory()->professional($this->clinic, ClinicRole::from($role))->create([
            'name' => 'Carla Desativada',
            'is_active' => false,
        ]);

        Passport::actingAs($this->admin);

        $this->getJson('/api/v1/professionals')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $desativado->id)
            ->assertJsonPath('data.0.is_active', false);
    })->with(['professional']);

    it('não lista profissional nem owner de outra clínica', function (): void {
        $outraClinica = Clinic::factory()->create();
        User::factory()->professional($outraClinica)->create(['name' => 'Profissional Externo']);
        User::factory()->professional($outraClinica, ClinicRole::Owner)->create(['name' => 'Owner Externo']);

        $migradoParaOutraClinica = User::factory()->professional($this->clinic)->create(['name' => 'Profissional Migrado']);
        $migradoParaOutraClinica->update(['clinic_id' => $outraClinica->id]);

        Passport::actingAs($this->admin);

        $this->getJson('/api/v1/professionals')
            ->assertOk()
            ->assertExactJson(['data' => []]);
    });
});
