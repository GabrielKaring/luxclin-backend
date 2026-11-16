<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

function nonUuidRouteActor(string $role): User
{
    $clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

it('responde 404 NOT_FOUND, e não erro de servidor, ao identificador de rota que não é UUID', function (string $role, string $method, string $uri, array $body): void {
    Passport::actingAs(nonUuidRouteActor($role));

    $this->json($method, $uri, $body)
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');
})->with([
    'paciente pelo vínculo do model' => ['owner', 'GET', '/api/v1/clients/nao-e-uuid', []],
    'cancelar atendimento' => ['owner', 'PATCH', '/api/v1/appointments/nao-e-uuid/cancel', ['reason' => 'Paciente pediu para remarcar.']],
    'confirmar atendimento' => ['owner', 'PATCH', '/api/v1/appointments/nao-e-uuid/confirm', []],
    'marcar falta' => ['owner', 'PATCH', '/api/v1/appointments/nao-e-uuid/no-show', []],
    'fazer check-in' => ['owner', 'PATCH', '/api/v1/appointments/nao-e-uuid/check-in', []],
    'cancelar pelo portal' => ['client', 'PATCH', '/api/v1/portal/appointments/nao-e-uuid/cancel', []],
]);
