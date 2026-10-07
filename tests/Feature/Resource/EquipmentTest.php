<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Equipment;
use App\Models\Procedure;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\EquipmentReservations;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->admin = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->admin->assignRole('admin');

    $this->professional = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->professional->assignRole('professional');
});

// ─── GET /api/v1/equipment ───────────────────────────────────────────────────

it('GET /api/v1/equipment retorna lista paginada para admin', function (): void {
    Equipment::factory()->count(3)->create(['clinic_id' => $this->clinic->id]);

    Passport::actingAs($this->admin);

    $this->getJson('/api/v1/equipment')
        ->assertOk()
        ->assertJsonStructure(['data', 'meta']);
});

it('GET /api/v1/equipment retorna 403 para não-admin', function (): void {
    Passport::actingAs($this->professional);

    $this->getJson('/api/v1/equipment')->assertForbidden();
});

it('GET /api/v1/equipment não retorna equipamentos de outra clínica', function (): void {
    $otherClinic = Clinic::factory()->create();
    Equipment::factory()->create(['clinic_id' => $otherClinic->id, 'name' => 'Equipamento Outra Clínica']);

    Passport::actingAs($this->admin);

    $response = $this->getJson('/api/v1/equipment')->assertOk();
    $names = collect($response->json('data'))->pluck('name');

    expect($names)->not->toContain('Equipamento Outra Clínica');
});

it('GET /api/v1/equipment filtra por nome', function (): void {
    Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Laser Especial']);
    Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Maca Simples']);

    Passport::actingAs($this->admin);

    $response = $this->getJson('/api/v1/equipment?search=Laser')->assertOk();

    expect($response->json('data'))->toHaveCount(1)
        ->and($response->json('data.0.name'))->toBe('Laser Especial');
});

// ─── POST /api/v1/equipment ──────────────────────────────────────────────────

it('POST /api/v1/equipment cria equipamento e retorna 201', function (): void {
    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/equipment', [
        'name' => 'Laser CO2',
        'model' => 'XL-2000',
        'serial_number' => 'SN-1234',
    ])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Laser CO2')
        ->assertJsonPath('data.model', 'XL-2000')
        ->assertJsonPath('data.is_active', true);
});

it('POST /api/v1/equipment cria equipamento portátil sem sala', function (): void {
    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/equipment', ['name' => 'Equipamento Portátil'])
        ->assertCreated()
        ->assertJsonPath('data.room_id', null);
});

it('POST /api/v1/equipment vincula equipamento a uma sala', function (): void {
    $room = Room::factory()->create(['clinic_id' => $this->clinic->id]);

    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/equipment', [
        'name' => 'Equipamento Fixo',
        'room_id' => $room->id,
    ])
        ->assertCreated()
        ->assertJsonPath('data.room_id', $room->id);
});

it('POST /api/v1/equipment retorna 422 para sala de outra clínica', function (): void {
    $otherClinic = Clinic::factory()->create();
    $foreignRoom = Room::factory()->create(['clinic_id' => $otherClinic->id]);

    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/equipment', [
        'name' => 'Equipamento Vazado',
        'room_id' => $foreignRoom->id,
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('room_id', 'details');
});

it('POST /api/v1/equipment retorna 422 para nome duplicado na mesma clínica', function (): void {
    Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Equipamento Duplicado']);

    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/equipment', ['name' => 'Equipamento Duplicado'])
        ->assertUnprocessable();
});

it('POST /api/v1/equipment retorna 403 para não-admin', function (): void {
    Passport::actingAs($this->professional);

    $this->postJson('/api/v1/equipment', ['name' => 'Bloqueado'])->assertForbidden();
});

// ─── PUT /api/v1/equipment/{equipment} ───────────────────────────────────────

it('PUT /api/v1/equipment/{id} atualiza equipamento', function (): void {
    $equipment = Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Antigo']);

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/equipment/{$equipment->id}", [
        'name' => 'Atualizado',
        'model' => 'Model-X',
        'serial_number' => null,
        'room_id' => null,
    ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Atualizado')
        ->assertJsonPath('data.model', 'Model-X');
});

it('PUT /api/v1/equipment/{id} retorna 404 para equipamento de outra clínica', function (): void {
    $otherClinic = Clinic::factory()->create();
    $otherEquipment = Equipment::factory()->create(['clinic_id' => $otherClinic->id]);

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/equipment/{$otherEquipment->id}", ['name' => 'Hack'])
        ->assertNotFound();
});

// ─── DELETE /api/v1/equipment/{equipment} ────────────────────────────────────

it('DELETE /api/v1/equipment/{id} exclui equipamento e o tira da listagem e do lookup', function (): void {
    $equipment = Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Laser Removido']);

    Passport::actingAs($this->admin);

    $this->deleteJson("/api/v1/equipment/{$equipment->id}")->assertNoContent();

    $this->assertSoftDeleted('equipment', ['id' => $equipment->id]);

    $listados = collect($this->getJson('/api/v1/equipment')->assertOk()->json('data'))->pluck('name');
    $lookup = collect($this->getJson('/api/v1/equipment/lookup')->assertOk()->json('data'))->pluck('name');

    expect($listados)->not->toContain('Laser Removido')
        ->and($lookup)->not->toContain('Laser Removido');
});

it('DELETE /api/v1/equipment/{id} retorna 404 para equipamento de outra clínica', function (): void {
    $otherClinic = Clinic::factory()->create();
    $otherEquipment = Equipment::factory()->create(['clinic_id' => $otherClinic->id]);

    Passport::actingAs($this->admin);

    $this->deleteJson("/api/v1/equipment/{$otherEquipment->id}")->assertNotFound();
});

// ─── GET /api/v1/equipment/lookup ────────────────────────────────────────────

it('GET /api/v1/equipment/lookup devolve só id e nome dos ativos da clínica, ordenados por nome', function (): void {
    Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Ultrassom']);
    Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Criolipolise']);
    Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Laser CO2']);
    Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Maca Aposentada', 'is_active' => false]);
    Equipment::factory()->create(['clinic_id' => Clinic::factory()->create()->id, 'name' => 'Aparelho Alheio']);

    Passport::actingAs($this->admin);

    $data = $this->getJson('/api/v1/equipment/lookup')->assertOk()->json('data');

    expect(array_column($data, 'name'))->toBe(['Criolipolise', 'Laser CO2', 'Ultrassom'])
        ->and(array_keys($data[0]))->toBe(['id', 'name']);
});

it('GET /api/v1/equipment/lookup devolve mais de quinze equipamentos numa resposta só, sem envelope de paginação', function (): void {
    Equipment::factory()->count(20)->create(['clinic_id' => $this->clinic->id]);

    Passport::actingAs($this->admin);

    $response = $this->getJson('/api/v1/equipment/lookup')->assertOk();

    expect($response->json('data'))->toHaveCount(20)
        ->and(array_keys($response->json()))->toBe(['data']);
});

it('GET /api/v1/equipment/lookup exige autenticação e recusa quem não é admin nem owner', function (): void {
    $this->getJson('/api/v1/equipment/lookup')
        ->assertUnauthorized()
        ->assertJsonPath('code', 'UNAUTHENTICATED');

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    foreach (['receptionist', 'professional', 'client'] as $role) {
        $actor = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
        $actor->assignRole($role);

        Passport::actingAs($actor);

        $this->getJson('/api/v1/equipment/lookup')
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');
    }
});

// ─── Sessões realizadas com o equipamento ────────────────────────────────────

function equipmentSession(Equipment $equipment, AppointmentStatus $status, ?Clinic $clinic = null): Appointment
{
    $clinic ??= test()->clinic;

    return EquipmentReservations::reserve(Appointment::factory()->create([
        'clinic_id' => $clinic->id,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $clinic->id])->id,
        'status' => $status,
    ]), $equipment);
}

it('GET /api/v1/equipment conta em sessions_count só os atendimentos concluídos que reservaram o equipamento', function (): void {
    $equipment = Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Laser']);
    $unused = Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Ponteira']);

    equipmentSession($equipment, AppointmentStatus::Completed);
    equipmentSession($equipment, AppointmentStatus::Completed);

    foreach ([AppointmentStatus::Cancelled, AppointmentStatus::NoShow, AppointmentStatus::InProgress, AppointmentStatus::Pending] as $status) {
        equipmentSession($equipment, $status);
    }

    equipmentSession($equipment, AppointmentStatus::Completed)->delete();
    equipmentSession($equipment, AppointmentStatus::Completed, Clinic::factory()->create());

    Passport::actingAs($this->admin);

    $counts = collect($this->getJson('/api/v1/equipment')->assertOk()->json('data'))->pluck('sessions_count', 'id');

    expect($counts->all())->toBe([$equipment->id => 2, $unused->id => 0]);
});

it('devolve sessions_count na resposta de escrita do equipamento', function (Closure $request, int $expected): void {
    $equipment = Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Laser']);
    equipmentSession($equipment, AppointmentStatus::Completed);

    Passport::actingAs($this->admin);

    $request($equipment)
        ->assertSuccessful()
        ->assertJsonPath('data.sessions_count', $expected);
})->with([
    'criação' => [fn (Equipment $equipment) => test()->postJson('/api/v1/equipment', ['name' => 'Novo']), 0],
    'edição' => [fn (Equipment $equipment) => test()->putJson("/api/v1/equipment/{$equipment->id}", ['name' => 'Laser renomeado']), 1],
    'desativação' => [fn (Equipment $equipment) => test()->postJson("/api/v1/equipment/{$equipment->id}/deactivate"), 1],
    'ativação' => [fn (Equipment $equipment) => test()->postJson("/api/v1/equipment/{$equipment->id}/activate"), 1],
]);
