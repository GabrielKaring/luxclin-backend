<?php

declare(strict_types=1);

use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Equipment;
use App\Models\MaintenanceWindow;
use App\Models\Procedure;
use App\Models\Room;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\EquipmentReservations;
use Tests\TestCase;

uses(RefreshDatabase::class);

const RESERVATION_TIMEZONE = 'America/Sao_Paulo';
const RESERVATION_DATE = '2026-09-10';

beforeEach(function (): void {
    Carbon::setTestNow('2026-09-09 12:00:00');

    $this->clinic = Clinic::factory()->create(['timezone' => RESERVATION_TIMEZONE]);

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->receptionist = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->receptionist->assignRole('receptionist');

    $this->client = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);

    $this->professionals = User::factory()->count(2)->create(['clinic_id' => $this->clinic->id, 'is_active' => true])
        ->each(fn (User $professional) => $professional->assignRole('professional'));

    $this->rooms = Room::factory()->count(2)->create(['clinic_id' => $this->clinic->id]);

    [$this->first, $this->last] = Equipment::factory()->count(2)->create(['clinic_id' => $this->clinic->id, 'room_id' => null])
        ->sortBy('id')->values()->all();

    $this->combined = reservationProcedure($this->first, $this->last);
});

function reservationProcedure(Equipment ...$equipment): Procedure
{
    /** @var TestCase $test */
    $test = test();

    $procedure = EquipmentReservations::require(Procedure::factory()->create([
        'clinic_id' => $test->clinic->id,
        'duration_minutes' => 60,
    ]), ...$equipment);

    $procedure->professionals()->attach($test->professionals->pluck('id')->all());

    return $procedure;
}

function reservationLocal(string $time): string
{
    return Carbon::parse(RESERVATION_DATE.' '.$time, RESERVATION_TIMEZONE)->toIso8601String();
}

function reservationBook(Procedure $procedure, int $seat, string $time): TestResponse
{
    /** @var TestCase $test */
    $test = test();

    Passport::actingAs($test->receptionist);

    return $test->postJson('/api/v1/appointments', [
        'client_id' => $test->client->id,
        'professional_id' => $test->professionals[$seat]->id,
        'procedure_id' => $procedure->id,
        'room_id' => $test->rooms[$seat]->id,
        'starts_at' => reservationLocal($time),
    ]);
}

function reservationRemoveAndRestore(string $id): void
{
    $appointment = Appointment::findOrFail($id);
    $appointment->delete();
    $appointment->restore();
}

function reservationRival(Equipment $equipment, string $time): Appointment
{
    /** @var TestCase $test */
    $test = test();

    $startsAt = Carbon::parse(RESERVATION_DATE.' '.$time, RESERVATION_TIMEZONE)->utc();

    return EquipmentReservations::reserve(Appointment::factory()->create([
        'clinic_id' => $test->clinic->id,
        'client_id' => $test->client->id,
        'professional_id' => $test->professionals[1]->id,
        'procedure_id' => reservationProcedure($equipment)->id,
        'room_id' => $test->rooms[1]->id,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->copy()->addHour(),
    ]), $equipment);
}

function reservationEdit(string $id, Procedure $procedure, int $seat, string $time): TestResponse
{
    /** @var TestCase $test */
    $test = test();

    Passport::actingAs($test->receptionist);

    return $test->putJson("/api/v1/appointments/{$id}", [
        'professional_id' => $test->professionals[$seat]->id,
        'procedure_id' => $procedure->id,
        'room_id' => $test->rooms[$seat]->id,
        'starts_at' => reservationLocal($time),
    ]);
}

it('recusa com conflict=equipment o agendamento que disputa qualquer um dos equipamentos já reservados pelo procedimento', function (string $disputed): void {
    reservationBook($this->combined, 0, '10:00')->assertCreated();

    reservationBook(reservationProcedure($this->{$disputed}), 1, '10:30')
        ->assertStatus(409)
        ->assertJsonPath('code', 'RESOURCE_CONFLICT')
        ->assertJsonPath('conflict', 'equipment');
})->with([
    'o primeiro em ordem de id' => ['first'],
    'o último em ordem de id' => ['last'],
]);

it('reagendar libera os equipamentos no horário antigo e os reserva no novo', function (): void {
    $id = reservationBook($this->combined, 0, '10:00')->assertCreated()->json('data.id');

    reservationEdit($id, $this->combined, 0, '14:00')->assertOk();

    reservationBook(reservationProcedure($this->last), 1, '10:00')->assertCreated();

    reservationBook(reservationProcedure($this->first), 1, '14:00')
        ->assertStatus(409)
        ->assertJsonPath('conflict', 'equipment');
});

it('trocar o procedimento na edição troca os equipamentos reservados', function (): void {
    $replacement = Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'room_id' => null]);

    $id = reservationBook($this->combined, 0, '10:00')->assertCreated()->json('data.id');

    reservationEdit($id, reservationProcedure($replacement), 0, '10:00')->assertOk();

    reservationBook(reservationProcedure($replacement), 1, '10:00')
        ->assertStatus(409)
        ->assertJsonPath('conflict', 'equipment');

    reservationBook($this->combined, 1, '10:00')->assertCreated();
});

it('libera os equipamentos para outra reserva no mesmo horário quando o agendamento sai da agenda', function (Closure $release): void {
    $id = reservationBook($this->combined, 0, '10:00')->assertCreated()->json('data.id');

    $release($this, $id);

    reservationBook($this->combined, 1, '10:00')->assertCreated();
})->with([
    'cancelamento' => [function (TestCase $test, string $id): void {
        $test->patchJson("/api/v1/appointments/{$id}/cancel", ['reason' => 'Cliente desistiu'])->assertOk();
    }],
    'falta' => [function (TestCase $test, string $id): void {
        Carbon::setTestNow(Carbon::parse(RESERVATION_DATE.' 10:15', RESERVATION_TIMEZONE)->utc());
        $test->patchJson("/api/v1/appointments/{$id}/no-show")->assertOk();
        Carbon::setTestNow('2026-09-09 12:00:00');
    }],
]);

it('a disponibilidade da recepção não oferece horário em que algum equipamento exigido está reservado ou em manutenção', function (): void {
    reservationBook(reservationProcedure($this->last), 1, '10:00')->assertCreated();

    MaintenanceWindow::factory()->create([
        'clinic_id' => $this->clinic->id,
        'maintainable_type' => Equipment::class,
        'maintainable_id' => $this->last->id,
        'starts_at' => Carbon::parse(RESERVATION_DATE.' 14:00', RESERVATION_TIMEZONE)->utc(),
        'ends_at' => Carbon::parse(RESERVATION_DATE.' 15:00', RESERVATION_TIMEZONE)->utc(),
    ]);

    Passport::actingAs($this->receptionist);

    $slots = $this->getJson('/api/v1/appointments/availability?'.http_build_query([
        'professional_id' => $this->professionals[0]->id,
        'procedure_id' => $this->combined->id,
        'date' => RESERVATION_DATE,
    ]))->assertOk()->json('data');

    expect($slots)
        ->not->toContain(reservationLocal('10:00'))
        ->not->toContain(reservationLocal('14:00'))
        ->toContain(reservationLocal('08:00'))
        ->toContain(reservationLocal('12:00'));
});

it('agendamento em aberto removido e restaurado volta a ocupar os equipamentos na constraint do banco', function (): void {
    reservationRemoveAndRestore(reservationBook($this->combined, 0, '10:00')->assertCreated()->json('data.id'));

    expect(fn () => reservationRival($this->last, '10:30'))
        ->toThrow(QueryException::class, 'appointment_equipment_no_overlap');
});

it('agendamento cancelado removido e restaurado continua sem ocupar os equipamentos', function (): void {
    $id = reservationBook($this->combined, 0, '10:00')->assertCreated()->json('data.id');
    $this->patchJson("/api/v1/appointments/{$id}/cancel", ['reason' => 'Cliente desistiu'])->assertOk();

    reservationRemoveAndRestore($id);

    reservationBook($this->combined, 1, '10:00')->assertCreated();
});
