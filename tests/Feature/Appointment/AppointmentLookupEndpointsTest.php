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
use Tests\Support\EquipmentReservations;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->receptionist = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->receptionist->assignRole('receptionist');

    $this->procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'equipment_id' => null]);
});

// ─── GET /api/v1/procedures/{procedure}/professionals ────────────────────────

it('GET professionals retorna id e nome dos profissionais vinculados', function (): void {
    $professional = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'is_active' => true,
        'name' => 'Ana Lima',
    ]);
    $this->procedure->professionals()->attach($professional->id);

    Passport::actingAs($this->receptionist);

    $this->getJson("/api/v1/procedures/{$this->procedure->id}/professionals")
        ->assertOk()
        ->assertExactJson(['data' => [['id' => $professional->id, 'name' => 'Ana Lima']]]);
});

it('GET professionals retorna 422 para procedimento de outra clínica', function (): void {
    $otherClinic = Clinic::factory()->create();
    $foreign = Procedure::factory()->create(['clinic_id' => $otherClinic->id]);

    Passport::actingAs($this->receptionist);

    $this->getJson("/api/v1/procedures/{$foreign->id}/professionals")
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR');
});

it('GET professionals retorna 403 para papel profissional', function (): void {
    $professional = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $professional->assignRole('professional');

    Passport::actingAs($professional);

    $this->getJson("/api/v1/procedures/{$this->procedure->id}/professionals")
        ->assertForbidden();
});

it('GET professionals retorna 401 sem autenticação', function (): void {
    $this->getJson("/api/v1/procedures/{$this->procedure->id}/professionals")
        ->assertUnauthorized();
});

// ─── GET /api/v1/procedures/{procedure}/rooms ────────────────────────────────

it('GET rooms retorna a sala que abriga o equipamento do procedimento', function (): void {
    $room = Room::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    Room::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);

    $equipment = Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'room_id' => $room->id]);
    $withEquipment = EquipmentReservations::require(
        Procedure::factory()->create(['clinic_id' => $this->clinic->id]),
        $equipment,
    );

    Passport::actingAs($this->receptionist);

    $this->getJson("/api/v1/procedures/{$withEquipment->id}/rooms")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $room->id);
});

it('GET rooms devolve a interseção das salas dos equipamentos exigidos', function (array $equipmentRooms, array $expectedRooms): void {
    $rooms = [
        'A' => Room::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]),
        'B' => Room::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]),
    ];

    $equipment = array_map(
        fn (?string $room): Equipment => Equipment::factory()->create([
            'clinic_id' => $this->clinic->id,
            'room_id' => $room === null ? null : $rooms[$room]->id,
        ]),
        $equipmentRooms,
    );
    EquipmentReservations::require($this->procedure, ...$equipment);

    Passport::actingAs($this->receptionist);

    $ids = $this->getJson("/api/v1/procedures/{$this->procedure->id}/rooms")
        ->assertOk()
        ->json('data.*.id');

    expect($ids)->toBe(array_map(fn (string $room): string => $rooms[$room]->id, $expectedRooms));
})->with([
    'dois fixos na mesma sala' => [['A', 'A'], ['A']],
    'portátil junto de fixo não restringe' => [[null, 'A'], ['A']],
    'fixos em salas diferentes' => [['A', 'B'], []],
]);

it('GET rooms retorna todas as salas ativas para procedimento sem equipamento', function (): void {
    Room::factory()->count(2)->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    Room::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => false]);

    Passport::actingAs($this->receptionist);

    $this->getJson("/api/v1/procedures/{$this->procedure->id}/rooms")
        ->assertOk()
        ->assertJsonCount(2, 'data');
});

it('GET rooms retorna 422 para procedimento inativo', function (): void {
    $inactive = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => false]);

    Passport::actingAs($this->receptionist);

    $this->getJson("/api/v1/procedures/{$inactive->id}/rooms")
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR');
});

it('GET rooms retorna 403 para papel cliente', function (): void {
    $client = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $client->assignRole('client');

    Passport::actingAs($client);

    $this->getJson("/api/v1/procedures/{$this->procedure->id}/rooms")
        ->assertForbidden();
});
