<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\Equipment;
use App\Models\Procedure;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->admin = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->admin->assignRole('admin');
});

// ─── Atualização mantendo o próprio nome ─────────────────────────────────────

it('PUT /api/v1/rooms/{id} permite salvar mantendo o mesmo nome', function (): void {
    $room = Room::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Sala Estável']);

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/rooms/{$room->id}", ['name' => 'Sala Estável', 'capacity' => 7])
        ->assertOk()
        ->assertJsonPath('data.name', 'Sala Estável')
        ->assertJsonPath('data.capacity', 7);
});

it('PUT /api/v1/equipment/{id} permite salvar mantendo o mesmo nome', function (): void {
    $equipment = Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Laser Estável']);

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/equipment/{$equipment->id}", [
        'name' => 'Laser Estável',
        'model' => 'Model-Z',
        'serial_number' => null,
        'room_id' => null,
    ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Laser Estável')
        ->assertJsonPath('data.model', 'Model-Z');
});

it('PUT /api/v1/procedures/{id} permite salvar mantendo o mesmo nome', function (): void {
    $procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'name' => 'Limpeza Estável',
    ]);

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/procedures/{$procedure->id}", [
        'name' => 'Limpeza Estável',
        'duration_minutes' => 60,
        'price' => 300.00,
        'commission_type' => 'percentage',
        'commission_value' => 20,
        'equipment_ids' => [],
    ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Limpeza Estável')
        ->assertJsonPath('data.duration_minutes', 60);
});

// ─── Atualização com nome de outro registro ──────────────────────────────────

it('PUT /api/v1/rooms/{id} retorna 422 ao assumir o nome de outra sala da clínica', function (): void {
    Room::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Sala Ocupada']);
    $room = Room::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Sala Livre']);

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/rooms/{$room->id}", ['name' => 'Sala Ocupada', 'capacity' => 2])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('name', 'details');
});

it('PUT /api/v1/rooms/{id} permite nome que só existe em outra clínica', function (): void {
    $otherClinic = Clinic::factory()->create();
    Room::factory()->create(['clinic_id' => $otherClinic->id, 'name' => 'Sala Homônima']);

    $room = Room::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Sala Própria']);

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/rooms/{$room->id}", ['name' => 'Sala Homônima', 'capacity' => 2])
        ->assertOk()
        ->assertJsonPath('data.name', 'Sala Homônima');
});
