<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\Equipment;
use App\Models\Procedure;
use App\Models\Room;
use App\Models\User;
use App\Services\Appointment\AppointmentLookupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\EquipmentReservations;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->actor = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->actor->assignRole('receptionist');

    $this->service = app(AppointmentLookupService::class);
});

// ─── professionalsForProcedure ───────────────────────────────────────────────

it('retorna apenas os profissionais ativos vinculados, ordenados por nome', function (): void {
    $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);

    $bruna = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true, 'name' => 'Bruna']);
    $alice = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true, 'name' => 'Alice']);
    $inactive = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => false, 'name' => 'Carla']);
    User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true, 'name' => 'Não vinculada']);

    $procedure->professionals()->attach([$bruna->id, $alice->id, $inactive->id]);

    $result = $this->service->professionalsForProcedure($this->actor, $procedure->id);

    expect($result->pluck('name')->all())->toBe(['Alice', 'Bruna']);
});

it('rejeita procedimento inativo no lookup de profissionais', function (): void {
    $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => false]);

    $this->service->professionalsForProcedure($this->actor, $procedure->id);
})->throws(ValidationException::class);

// ─── roomsForProcedure ───────────────────────────────────────────────────────

it('equipamento sem sala definida libera todas as salas ativas', function (): void {
    $equipment = Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'room_id' => null]);
    $procedure = EquipmentReservations::require(Procedure::factory()->create(['clinic_id' => $this->clinic->id]), $equipment);

    $rooms = Room::factory()->count(2)->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);

    $result = $this->service->roomsForProcedure($this->actor, $procedure->id);

    expect($result->pluck('id')->sort()->values()->all())
        ->toBe($rooms->pluck('id')->sort()->values()->all());
});

it('não retorna salas de outra clínica no lookup', function (): void {
    $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);

    $otherClinic = Clinic::factory()->create();
    Room::factory()->create(['clinic_id' => $otherClinic->id, 'is_active' => true]);

    expect($this->service->roomsForProcedure($this->actor, $procedure->id))->toBeEmpty();
});

it('rejeita procedimento de outra clínica no lookup de salas', function (): void {
    $otherClinic = Clinic::factory()->create();
    $procedure = Procedure::factory()->create(['clinic_id' => $otherClinic->id]);

    $this->service->roomsForProcedure($this->actor, $procedure->id);
})->throws(ValidationException::class);
