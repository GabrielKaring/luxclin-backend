<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Equipment;
use App\Models\MaintenanceWindow;
use App\Models\Procedure;
use App\Models\ProfessionalAbsence;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\EquipmentReservations;

uses(RefreshDatabase::class);

const OCCUPANCY_TIMEZONE = 'America/Sao_Paulo';
const OCCUPANCY_DATE = '2026-09-10';

function occupancyAt(string $time): Carbon
{
    return Carbon::parse(OCCUPANCY_DATE." {$time}", OCCUPANCY_TIMEZONE)->utc();
}

function occupancySlot(string $time): string
{
    return Carbon::parse(OCCUPANCY_DATE." {$time}", OCCUPANCY_TIMEZONE)->toISOString();
}

/** @return list<string> */
function occupancyFullDay(): array
{
    $slots = [];

    for ($cursor = Carbon::parse(OCCUPANCY_DATE.' 08:00', OCCUPANCY_TIMEZONE); $cursor->lte(Carbon::parse(OCCUPANCY_DATE.' 17:00', OCCUPANCY_TIMEZONE)); $cursor->addMinutes(30)) {
        $slots[] = $cursor->toISOString();
    }

    return $slots;
}

/**
 * @param  list<string>  $times
 * @return list<string>
 */
function occupancyDayWithout(array $times): array
{
    $removed = array_map(occupancySlot(...), $times);

    return array_values(array_filter(occupancyFullDay(), fn (string $slot): bool => ! in_array($slot, $removed, true)));
}

function occupancyMember(Clinic $clinic, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

function occupancyAbsence(User $professional, string $clinicId, string $from, string $to): ProfessionalAbsence
{
    return ProfessionalAbsence::factory()->create([
        'user_id' => $professional->id,
        'clinic_id' => $clinicId,
        'starts_at' => occupancyAt($from),
        'ends_at' => occupancyAt($to),
    ]);
}

function occupancyMaintenance(string $type, string $id, string $clinicId, string $from, string $to): MaintenanceWindow
{
    return MaintenanceWindow::factory()->create([
        'clinic_id' => $clinicId,
        'maintainable_type' => $type,
        'maintainable_id' => $id,
        'starts_at' => occupancyAt($from),
        'ends_at' => occupancyAt($to),
    ]);
}

/** @return list<string> */
function occupancyReceptionSlots(?Procedure $procedure = null): array
{
    $test = test();

    Passport::actingAs($test->receptionist);

    return $test->getJson('/api/v1/appointments/availability?'.http_build_query([
        'professional_id' => $test->professional->id,
        'procedure_id' => ($procedure ?? $test->procedure)->id,
        'date' => OCCUPANCY_DATE,
    ]))->assertOk()->json('data');
}

function occupancyPortal(): TestResponse
{
    $test = test();

    Passport::actingAs($test->client);

    return $test->getJson('/api/v1/portal/availability?'.http_build_query([
        'procedure_id' => $test->procedure->id,
        'date' => OCCUPANCY_DATE,
    ]))->assertOk();
}

function occupancyQueryCount(callable $request): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();

    $request();

    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $count;
}

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::parse('2026-09-09 09:00:00', OCCUPANCY_TIMEZONE)->utc());

    $this->clinic = Clinic::factory()->create(['timezone' => OCCUPANCY_TIMEZONE]);
    $this->receptionist = occupancyMember($this->clinic, 'receptionist');
    $this->client = occupancyMember($this->clinic, 'client');
    $this->professional = User::factory()->professional($this->clinic)->create(['is_active' => true]);
    $this->room = Room::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'duration_minutes' => 60,
        'available_online' => true,
    ]);
    $this->procedure->professionals()->attach($this->professional->id);
});

describe('grade da recepção', function (): void {
    it('remove os horários que sobrepõem a ausência do profissional e mantém os encostados, ignorando a ausência de outro profissional', function (): void {
        occupancyAbsence($this->professional, $this->clinic->id, '11:00', '13:00');
        occupancyAbsence(User::factory()->professional($this->clinic)->create(['is_active' => true]), $this->clinic->id, '14:00', '16:00');

        expect(occupancyReceptionSlots())->toBe(occupancyDayWithout(['10:30', '11:00', '11:30', '12:00', '12:30']));
    });

    it('remove os horários que sobrepõem a manutenção da única sala ativa', function (): void {
        occupancyMaintenance(Room::class, $this->room->id, $this->clinic->id, '11:00', '13:00');

        expect(occupancyReceptionSlots())->toBe(occupancyDayWithout(['10:30', '11:00', '11:30', '12:00', '12:30']));
    });

    it('continua oferecendo o horário quando outra sala ativa está livre durante a manutenção', function (): void {
        Room::factory()->create(['clinic_id' => $this->clinic->id]);
        occupancyMaintenance(Room::class, $this->room->id, $this->clinic->id, '11:00', '13:00');

        expect(occupancyReceptionSlots())->toBe(occupancyFullDay());
    });

    it('remove os horários que sobrepõem a manutenção do equipamento do procedimento e ignora a de outro equipamento', function (): void {
        $equipment = Equipment::factory()->create(['clinic_id' => $this->clinic->id]);
        $other = Equipment::factory()->create(['clinic_id' => $this->clinic->id]);
        EquipmentReservations::require($this->procedure, $equipment);

        occupancyMaintenance(Equipment::class, $equipment->id, $this->clinic->id, '11:00', '13:00');
        occupancyMaintenance(Equipment::class, $other->id, $this->clinic->id, '14:00', '16:00');

        expect(occupancyReceptionSlots())->toBe(occupancyDayWithout(['10:30', '11:00', '11:30', '12:00', '12:30']));
    });

    it('remove o horário em que a única sala compatível está ocupada, mesmo com outra sala ativa livre', function (): void {
        Room::factory()->create(['clinic_id' => $this->clinic->id]);
        EquipmentReservations::require($this->procedure, Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'room_id' => $this->room->id]));

        Appointment::factory()->create([
            'clinic_id' => $this->clinic->id,
            'client_id' => $this->client->id,
            'professional_id' => User::factory()->professional($this->clinic)->create(['is_active' => true])->id,
            'procedure_id' => Procedure::factory()->create(['clinic_id' => $this->clinic->id])->id,
            'room_id' => $this->room->id,
            'starts_at' => occupancyAt('11:00'),
            'ends_at' => occupancyAt('12:00'),
            'status' => AppointmentStatus::Confirmed,
        ]);

        expect(occupancyReceptionSlots())->toBe(occupancyDayWithout(['10:30', '11:00', '11:30']));
    });

    it('não oferece horário nenhum quando os equipamentos exigidos ficam fixos em salas diferentes', function (): void {
        $otherRoom = Room::factory()->create(['clinic_id' => $this->clinic->id]);
        EquipmentReservations::require(
            $this->procedure,
            Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'room_id' => $this->room->id]),
            Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'room_id' => $otherRoom->id]),
        );

        expect(occupancyReceptionSlots())->toBe([]);
    });

    it('ignora ausência e manutenção lançadas por outra clínica sobre os mesmos ids', function (): void {
        $other = Clinic::factory()->create(['timezone' => OCCUPANCY_TIMEZONE]);

        occupancyAbsence($this->professional, $other->id, '09:00', '11:00');
        occupancyMaintenance(Room::class, $this->room->id, $other->id, '13:00', '15:00');

        expect(occupancyReceptionSlots())->toBe(occupancyFullDay());
    });

    it('não aumenta o número de queries quando o dia tem mais horários a varrer', function (): void {
        occupancyAbsence($this->professional, $this->clinic->id, '11:00', '13:00');
        occupancyMaintenance(Room::class, $this->room->id, $this->clinic->id, '14:00', '15:00');

        occupancyReceptionSlots();

        $wholeDay = occupancyQueryCount(fn () => occupancyReceptionSlots());

        Carbon::setTestNow(Carbon::parse(OCCUPANCY_DATE.' 15:00:00', OCCUPANCY_TIMEZONE)->utc());

        $lastHours = occupancyQueryCount(fn () => occupancyReceptionSlots());

        expect($wholeDay)->toBe($lastHours);
    });
});

describe('grade do portal', function (): void {
    it('oferece o horário com outro profissional livre quando um está ausente e remove quando todos estão ausentes', function (): void {
        $second = User::factory()->professional($this->clinic)->create(['is_active' => true]);
        $this->procedure->professionals()->attach($second->id);

        occupancyAbsence($this->professional, $this->clinic->id, '11:00', '13:00');
        occupancyAbsence($second, $this->clinic->id, '12:00', '14:00');

        $holders = collect(occupancyPortal()->json('data'))->pluck('professional.id', 'starts_at');

        expect($holders->get(occupancySlot('11:00')))->toBe($second->id)
            ->and($holders->has(occupancySlot('12:00')))->toBeFalse()
            ->and($holders->get(occupancySlot('13:00')))->toBe($this->professional->id);
    });

    it('não aumenta o número de queries com o número de profissionais habilitados', function (): void {
        occupancyAbsence($this->professional, $this->clinic->id, '11:00', '13:00');

        occupancyPortal();

        $single = occupancyQueryCount(fn () => occupancyPortal());

        foreach (range(1, 3) as $ignored) {
            $professional = User::factory()->professional($this->clinic)->create(['is_active' => true]);
            $this->procedure->professionals()->attach($professional->id);
            occupancyAbsence($professional, $this->clinic->id, '14:00', '15:00');
        }

        $many = occupancyQueryCount(fn () => occupancyPortal());

        expect($many)->toBe($single);
    });
});

it('sugere no 409 só horários fora da manutenção da sala escolhida e da ausência do profissional', function (): void {
    Room::factory()->create(['clinic_id' => $this->clinic->id]);

    Appointment::factory()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->procedure->id,
        'room_id' => $this->room->id,
        'starts_at' => occupancyAt('10:00'),
        'ends_at' => occupancyAt('11:00'),
        'status' => AppointmentStatus::Confirmed,
    ]);

    occupancyMaintenance(Room::class, $this->room->id, $this->clinic->id, '11:00', '12:00');
    occupancyAbsence($this->professional, $this->clinic->id, '13:00', '14:00');

    Passport::actingAs($this->receptionist);

    $response = $this->postJson('/api/v1/appointments', [
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->procedure->id,
        'room_id' => $this->room->id,
        'starts_at' => occupancySlot('10:00'),
    ])->assertConflict()->assertJsonPath('conflict', 'professional');

    expect($response->json('suggestions'))->toBe([
        occupancySlot('12:00'),
        occupancySlot('14:00'),
        occupancySlot('14:30'),
    ]);
});
