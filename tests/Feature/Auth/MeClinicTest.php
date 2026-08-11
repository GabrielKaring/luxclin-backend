<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;


uses(RefreshDatabase::class);

const ME_URL = '/api/v1/me';

function meMember(string $clinicId, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    $user = User::factory()->create(['clinic_id' => $clinicId]);
    $user->assignRole($role);

    return $user;
}

it('informa no perfil que a clínica trabalha com comissão', function (): void {
    $clinic = Clinic::factory()->create(['uses_commission' => true]);

    Passport::actingAs(meMember($clinic->id, 'admin'));

    $this->getJson(ME_URL)
        ->assertOk()
        ->assertJsonStructure(['data' => ['clinic' => ['id', 'name', 'uses_commission']]])
        ->assertJsonPath('data.clinic.id', $clinic->id)
        ->assertJsonPath('data.clinic.uses_commission', true);
});

it('informa no perfil que a clínica não trabalha com comissão, ignorando a configuração de outra clínica', function (): void {
    $clinic = Clinic::factory()->create(['uses_commission' => false]);
    Clinic::factory()->create(['uses_commission' => true]);

    Passport::actingAs(meMember($clinic->id, 'owner'));

    $this->getJson(ME_URL)
        ->assertOk()
        ->assertJsonPath('data.clinic.id', $clinic->id)
        ->assertJsonPath('data.clinic.uses_commission', false);
});

it('entrega a configuração de comissão ao profissional, que não pode ler as configurações da clínica', function (): void {
    $clinic = Clinic::factory()->create(['uses_commission' => false]);

    Passport::actingAs(meMember($clinic->id, 'professional'));

    $this->getJson('/api/v1/clinic/settings')->assertForbidden();

    $this->getJson(ME_URL)
        ->assertOk()
        ->assertJsonPath('data.clinic.uses_commission', false);
});
