<?php

declare(strict_types=1);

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
        $bruna = professionalLookupUser($this->clinic, 'professional', ['name' => 'Bruna Souza']);
        $ana = professionalLookupUser($this->clinic, 'professional', ['name' => 'Ana Lima']);
        $owner = professionalLookupUser($this->clinic, 'owner', ['name' => 'Beatriz Dona']);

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
        $desativado = professionalLookupUser($this->clinic, $role, [
            'name' => 'Carla Desativada',
            'is_active' => false,
        ]);

        Passport::actingAs($this->admin);

        $this->getJson('/api/v1/professionals')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $desativado->id)
            ->assertJsonPath('data.0.is_active', false);
    })->with(['professional', 'owner']);

    it('não lista profissional nem owner de outra clínica', function (): void {
        $outraClinica = Clinic::factory()->create();
        professionalLookupUser($outraClinica, 'professional', ['name' => 'Profissional Externo']);
        professionalLookupUser($outraClinica, 'owner', ['name' => 'Owner Externo']);

        $migradoParaOutraClinica = professionalLookupUser($this->clinic, 'professional', ['name' => 'Profissional Migrado']);
        $migradoParaOutraClinica->update(['clinic_id' => $outraClinica->id]);

        Passport::actingAs($this->admin);

        $this->getJson('/api/v1/professionals')
            ->assertOk()
            ->assertExactJson(['data' => []]);
    });

    it('responde 200 com data vazio quando a clínica não tem profissionais', function (): void {
        Passport::actingAs($this->admin);

        $this->getJson('/api/v1/professionals')
            ->assertOk()
            ->assertExactJson(['data' => []]);
    });

    it('permite acesso a papel administrativo e de recepção', function (string $role): void {
        Passport::actingAs(professionalLookupUser($this->clinic, $role, ['is_active' => true]));

        $this->getJson('/api/v1/professionals')->assertOk();
    })->with(['admin', 'owner', 'receptionist']);

    it('recusa com 403 papel sem acesso à listagem', function (string $role): void {
        Passport::actingAs(professionalLookupUser($this->clinic, $role, ['is_active' => true]));

        $this->getJson('/api/v1/professionals')
            ->assertForbidden()
            ->assertJson(['error' => true, 'code' => 'FORBIDDEN']);
    })->with(['professional', 'client']);

    it('recusa com 401 requisição sem autenticação', function (): void {
        $this->getJson('/api/v1/professionals')->assertUnauthorized();
    });
});
