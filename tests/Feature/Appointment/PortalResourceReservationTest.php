<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Equipment;
use App\Models\MaintenanceWindow;
use App\Models\Procedure;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Tests\Support\EquipmentReservations;
use Tests\Support\PortalFixtures;
use Tests\TestCase;

uses(RefreshDatabase::class);

const PORTAL_RESERVATION_TIMEZONE = 'America/Sao_Paulo';
const PORTAL_RESERVATION_DATE = '2026-09-10';

beforeEach(function (): void {
    Carbon::setTestNow('2026-09-09 12:00:00');

    PortalFixtures::boot($this, ['timezone' => PORTAL_RESERVATION_TIMEZONE]);

    $this->colleague = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->colleague->assignRole('professional');
    PortalFixtures::enableProfessional($this->procedure, $this->colleague);

    $this->receptionist = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->receptionist->assignRole('receptionist');
});

function portalReservationAt(string $time): Carbon
{
    return Carbon::parse(PORTAL_RESERVATION_DATE.' '.$time, PORTAL_RESERVATION_TIMEZONE);
}

function portalReservationBook(User $professional, string $time, ?Procedure $procedure = null): TestResponse
{
    /** @var TestCase $test */
    $test = test();

    Passport::actingAs($test->client);

    return $test->postJson('/api/v1/portal/appointments', [
        'professional_id' => $professional->id,
        'procedure_id' => ($procedure ?? $test->procedure)->id,
        'starts_at' => portalReservationAt($time)->toIso8601String(),
    ]);
}

function portalReservationReceptionBook(User $professional, Room $room, string $time, Procedure $procedure): TestResponse
{
    /** @var TestCase $test */
    $test = test();

    Passport::actingAs($test->receptionist);

    return $test->postJson('/api/v1/appointments', [
        'client_id' => $test->client->id,
        'professional_id' => $professional->id,
        'procedure_id' => $procedure->id,
        'room_id' => $room->id,
        'starts_at' => portalReservationAt($time)->toIso8601String(),
    ]);
}

/** @return list<string> */
function portalReservationInstants(array $startsAt): array
{
    return array_map(fn (string $value): string => Carbon::parse($value)->utc()->toIso8601String(), $startsAt);
}

/** @return list<string> */
function portalReservationPortalGrid(?Procedure $procedure = null): array
{
    /** @var TestCase $test */
    $test = test();

    Passport::actingAs($test->client);

    $data = $test->getJson('/api/v1/portal/availability?'.http_build_query([
        'procedure_id' => ($procedure ?? $test->procedure)->id,
        'date' => PORTAL_RESERVATION_DATE,
    ]))->assertOk()->json('data');

    return portalReservationInstants(array_column($data, 'starts_at'));
}

/** @return list<string> */
function portalReservationReceptionGrid(User $professional): array
{
    /** @var TestCase $test */
    $test = test();

    Passport::actingAs($test->receptionist);

    return portalReservationInstants($test->getJson('/api/v1/appointments/availability?'.http_build_query([
        'professional_id' => $professional->id,
        'procedure_id' => $test->procedure->id,
        'date' => PORTAL_RESERVATION_DATE,
    ]))->assertOk()->json('data'));
}

function portalReservationInstant(string $time): string
{
    return portalReservationAt($time)->utc()->toIso8601String();
}

function portalReservationOccupy(?Room $room, string $time, ?User $professional = null): Appointment
{
    /** @var TestCase $test */
    $test = test();

    $professional ??= tap(User::factory()->create(['clinic_id' => $test->clinic->id, 'is_active' => true]))
        ->assignRole('professional');

    return Appointment::factory()->create([
        'clinic_id' => $test->clinic->id,
        'client_id' => $test->client->id,
        'professional_id' => $professional->id,
        'procedure_id' => $test->procedure->id,
        'room_id' => $room?->id,
        'starts_at' => portalReservationAt($time)->utc(),
        'ends_at' => portalReservationAt($time)->utc()->addHour(),
        'status' => AppointmentStatus::Pending,
    ]);
}

function portalReservationMaintenance(Room|Equipment $resource, string $time): void
{
    /** @var TestCase $test */
    $test = test();

    MaintenanceWindow::factory()->create([
        'clinic_id' => $test->clinic->id,
        'maintainable_type' => $resource::class,
        'maintainable_id' => $resource->id,
        'starts_at' => portalReservationAt($time)->utc(),
        'ends_at' => portalReservationAt($time)->utc()->addHour(),
    ]);
}

function portalReservationEquipment(?Room $room = null): Equipment
{
    /** @var TestCase $test */
    $test = test();

    return Equipment::factory()->create(['clinic_id' => $test->clinic->id, 'room_id' => $room?->id]);
}

it('recusa o segundo agendamento do portal no horário da única sala e tira o horário das duas grades', function (): void {
    $created = portalReservationBook($this->professional, '09:00')->assertCreated();

    expect(Appointment::findOrFail($created->json('data.id'))->room_id)->toBe($this->room->id);

    portalReservationBook($this->colleague, '09:00')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('starts_at', 'details');

    expect(Appointment::count())->toBe(1)
        ->and(portalReservationPortalGrid())
        ->not->toContain(portalReservationInstant('09:00'))
        ->toContain(portalReservationInstant('10:00'))
        ->and(portalReservationReceptionGrid($this->colleague))
        ->not->toContain(portalReservationInstant('09:00'))
        ->toContain(portalReservationInstant('10:00'));
});

it('reserva pelo portal todos os equipamentos do procedimento e a recepção que disputa um deles recebe conflict=equipment', function (): void {
    $this->room->forceFill(['name' => 'Sala A'])->save();
    $second = Room::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Sala B']);
    [$laser, $cooler] = [portalReservationEquipment(), portalReservationEquipment()];
    EquipmentReservations::require($this->procedure, $laser, $cooler);

    $id = portalReservationBook($this->professional, '09:00')->assertCreated()->json('data.id');

    expect(Appointment::findOrFail($id)->equipment()->allRelatedIds()->sort()->values()->all())
        ->toBe(collect([$laser->id, $cooler->id])->sort()->values()->all());

    $rival = EquipmentReservations::require(Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'duration_minutes' => 60,
    ]), $cooler);
    $rival->professionals()->attach($this->colleague->id);

    portalReservationReceptionBook($this->colleague, $second, '09:30', $rival)
        ->assertStatus(409)
        ->assertJsonPath('conflict', 'equipment');
});

it('recusa no portal com 422 em starts_at o horário cujo equipamento a recepção já reservou, mesmo com outra sala livre', function (): void {
    Room::factory()->create(['clinic_id' => $this->clinic->id]);
    $laser = portalReservationEquipment();
    EquipmentReservations::require($this->procedure, $laser);

    portalReservationReceptionBook($this->professional, $this->room, '09:00', $this->procedure)->assertCreated();

    portalReservationBook($this->colleague, '09:30')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('starts_at', 'details');

    expect(Appointment::where('professional_id', $this->colleague->id)->exists())->toBeFalse();
});

it('grava no portal a primeira sala compatível em ordem de nome que está livre e fora de manutenção', function (): void {
    $this->room->forceFill(['name' => 'Sala D'])->save();
    $roomC = Room::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Sala C']);
    $roomB = Room::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Sala B']);
    $roomA = Room::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Sala A']);

    portalReservationMaintenance($roomA, '09:00');
    portalReservationOccupy($roomB, '09:00');

    $id = portalReservationBook($this->professional, '09:00')->assertCreated()->json('data.id');

    expect(Appointment::findOrFail($id)->room_id)->toBe($roomC->id);
});

it('recusa no portal com 422 em starts_at o recurso em manutenção', function (Closure $maintain): void {
    $maintain->call($this);

    portalReservationBook($this->professional, '09:00')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('starts_at', 'details')
        ->assertJsonMissingValidationErrors(['room_id', 'procedure_id'], 'details');
})->with([
    'todas as salas compatíveis' => [function (): void {
        portalReservationMaintenance($this->room, '09:00');
        portalReservationMaintenance(Room::factory()->create(['clinic_id' => $this->clinic->id]), '09:00');
    }],
    'um equipamento do procedimento' => [function (): void {
        $laser = portalReservationEquipment();
        EquipmentReservations::require($this->procedure, $laser);
        portalReservationMaintenance($laser, '09:00');
    }],
]);

it('recusa no portal o procedimento cujos equipamentos ficam fixos em salas diferentes, sem sala compatível', function (): void {
    $other = Room::factory()->create(['clinic_id' => $this->clinic->id]);
    EquipmentReservations::require(
        $this->procedure,
        portalReservationEquipment($this->room),
        portalReservationEquipment($other),
    );

    portalReservationBook($this->professional, '09:00')
        ->assertUnprocessable()
        ->assertJsonPath('details.starts_at.0', 'Não há sala compatível com este procedimento.');

    expect(Appointment::count())->toBe(0);
});

it('tira da grade do portal o horário em que a sala do equipamento fixo está ocupada, mesmo com outra sala livre', function (): void {
    Room::factory()->create(['clinic_id' => $this->clinic->id]);
    EquipmentReservations::require($this->procedure, portalReservationEquipment($this->room));

    portalReservationOccupy($this->room, '10:00');

    expect(portalReservationPortalGrid())
        ->not->toContain(portalReservationInstant('10:00'))
        ->toContain(portalReservationInstant('11:00'));
});

it('conta o agendamento sem sala como uma sala ocupada na grade', function (): void {
    $second = Room::factory()->create(['clinic_id' => $this->clinic->id]);

    portalReservationOccupy(null, '10:00');
    portalReservationOccupy($second, '10:00');

    expect(portalReservationPortalGrid())
        ->not->toContain(portalReservationInstant('10:00'))
        ->toContain(portalReservationInstant('11:00'));
});
