<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\Equipment;
use App\Models\Procedure;
use App\Models\Room;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

function inactiveResourceIn(string $segment, string $clinicId, array $attributes = []): Model
{
    $attributes = [...$attributes, 'clinic_id' => $clinicId, 'is_active' => false];

    return match ($segment) {
        'procedures' => Procedure::factory()->create($attributes),
        'equipment' => Equipment::factory()->create($attributes),
        'rooms' => Room::factory()->create($attributes),
    };
}

function activationUrl(string $segment, string $id): string
{
    return "/api/v1/{$segment}/{$id}/activate";
}

function deactivationUrl(string $segment, string $id): string
{
    return "/api/v1/{$segment}/{$id}/deactivate";
}

function activeResourceIn(string $segment, string $clinicId, array $attributes = []): Model
{
    $attributes = [...$attributes, 'clinic_id' => $clinicId, 'is_active' => true];

    return match ($segment) {
        'procedures' => Procedure::factory()->create($attributes),
        'equipment' => Equipment::factory()->create($attributes),
        'rooms' => Room::factory()->create($attributes),
    };
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->admin = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->admin->assignRole('admin');

    $this->owner = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->owner->assignRole('owner');
});

it('reativa o recurso inativo e continua ativo quando a reativação se repete', function (string $segment): void {
    $resource = inactiveResourceIn($segment, $this->clinic->id);

    Passport::actingAs($this->admin);

    $this->postJson(activationUrl($segment, $resource->id))
        ->assertOk()
        ->assertJsonPath('data.id', $resource->id)
        ->assertJsonPath('data.is_active', true);

    $this->postJson(activationUrl($segment, $resource->id))
        ->assertOk()
        ->assertJsonPath('data.is_active', true);

    $this->assertDatabaseHas($segment, ['id' => $resource->id, 'is_active' => true]);
})->with([
    'procedimento' => 'procedures',
    'equipamento' => 'equipment',
    'sala' => 'rooms',
]);

it('devolve o procedimento reativado com equipamentos e profissionais carregados', function (): void {
    $procedure = inactiveResourceIn('procedures', $this->clinic->id);
    $equipment = Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Laser CO2']);
    $procedure->equipment()->attach($equipment->id);

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    $professional = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $professional->assignRole('professional');
    $procedure->professionals()->attach($professional->id);

    Passport::actingAs($this->admin);

    $this->postJson(activationUrl('procedures', $procedure->id))
        ->assertOk()
        ->assertJsonPath('data.is_active', true)
        ->assertJsonCount(1, 'data.equipment')
        ->assertJsonPath('data.equipment.0.name', 'Laser CO2')
        ->assertJsonCount(1, 'data.professionals')
        ->assertJsonPath('data.professionals.0.id', $professional->id);
});

it('devolve o equipamento reativado com a sala carregada', function (): void {
    $room = Room::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Sala Azul']);
    $equipment = inactiveResourceIn('equipment', $this->clinic->id, ['room_id' => $room->id]);

    Passport::actingAs($this->admin);

    $this->postJson(activationUrl('equipment', $equipment->id))
        ->assertOk()
        ->assertJsonPath('data.is_active', true)
        ->assertJsonPath('data.room_id', $room->id)
        ->assertJsonPath('data.room.name', 'Sala Azul');
});

it('recusa a reativação a quem não está autenticado e a quem não é admin nem owner', function (string $segment): void {
    $resource = inactiveResourceIn($segment, $this->clinic->id);

    $this->postJson(activationUrl($segment, $resource->id))
        ->assertUnauthorized()
        ->assertJsonPath('code', 'UNAUTHENTICATED');

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    foreach (['receptionist', 'professional', 'client'] as $role) {
        $actor = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
        $actor->assignRole($role);

        Passport::actingAs($actor);

        $this->postJson(activationUrl($segment, $resource->id))
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');
    }

    $this->assertDatabaseHas($segment, ['id' => $resource->id, 'is_active' => false]);
})->with([
    'procedimento' => 'procedures',
    'equipamento' => 'equipment',
    'sala' => 'rooms',
]);

it('devolve 404 ao reativar id inexistente ou recurso de outra clínica', function (string $segment): void {
    $foreign = inactiveResourceIn($segment, Clinic::factory()->create()->id);

    Passport::actingAs($this->owner);

    $this->postJson(activationUrl($segment, (string) Str::uuid()))
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');

    $this->postJson(activationUrl($segment, $foreign->id))
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');

    $this->assertDatabaseHas($segment, ['id' => $foreign->id, 'is_active' => false]);
})->with([
    'procedimento' => 'procedures',
    'equipamento' => 'equipment',
    'sala' => 'rooms',
]);

it('desativa o recurso ativo e continua inativo quando a desativação se repete', function (string $segment): void {
    $resource = activeResourceIn($segment, $this->clinic->id);

    Passport::actingAs($this->admin);

    $this->postJson(deactivationUrl($segment, $resource->id))
        ->assertOk()
        ->assertJsonPath('data.id', $resource->id)
        ->assertJsonPath('data.is_active', false);

    $this->postJson(deactivationUrl($segment, $resource->id))
        ->assertOk()
        ->assertJsonPath('data.is_active', false);

    $this->assertDatabaseHas($segment, ['id' => $resource->id, 'is_active' => false, 'deleted_at' => null]);
})->with([
    'procedimento' => 'procedures',
    'equipamento' => 'equipment',
    'sala' => 'rooms',
]);

it('recusa a desativação a quem não está autenticado e a quem não é admin nem owner', function (string $segment): void {
    $resource = activeResourceIn($segment, $this->clinic->id);

    $this->postJson(deactivationUrl($segment, $resource->id))
        ->assertUnauthorized()
        ->assertJsonPath('code', 'UNAUTHENTICATED');

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    foreach (['receptionist', 'professional', 'client'] as $role) {
        $actor = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
        $actor->assignRole($role);

        Passport::actingAs($actor);

        $this->postJson(deactivationUrl($segment, $resource->id))
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');
    }

    $this->assertDatabaseHas($segment, ['id' => $resource->id, 'is_active' => true]);
})->with([
    'procedimento' => 'procedures',
    'equipamento' => 'equipment',
    'sala' => 'rooms',
]);

it('devolve 404 ao desativar id inexistente ou recurso de outra clínica', function (string $segment): void {
    $foreign = activeResourceIn($segment, Clinic::factory()->create()->id);

    Passport::actingAs($this->owner);

    $this->postJson(deactivationUrl($segment, (string) Str::uuid()))
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');

    $this->postJson(deactivationUrl($segment, $foreign->id))
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');

    $this->assertDatabaseHas($segment, ['id' => $foreign->id, 'is_active' => true]);
})->with([
    'procedimento' => 'procedures',
    'equipamento' => 'equipment',
    'sala' => 'rooms',
]);

it('devolve o procedimento desativado à listagem de ativos depois da reativação', function (): void {
    $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Limpeza de Pele']);

    Passport::actingAs($this->admin);

    $this->postJson(deactivationUrl('procedures', $procedure->id))->assertOk();

    $names = collect($this->getJson('/api/v1/procedures?active=true')->assertOk()->json('data'))->pluck('name');
    expect($names)->not->toContain('Limpeza de Pele');

    $this->postJson(activationUrl('procedures', $procedure->id))->assertOk();

    $names = collect($this->getJson('/api/v1/procedures?active=true')->assertOk()->json('data'))->pluck('name');
    expect($names)->toContain('Limpeza de Pele');
});
