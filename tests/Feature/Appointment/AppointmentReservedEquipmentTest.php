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
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\EquipmentReservations;
use Tests\TestCase;

uses(RefreshDatabase::class);

const RESERVED_LOWER_ID = '00000000-0000-4000-8000-000000000001';
const RESERVED_HIGHER_ID = '00000000-0000-4000-8000-000000000002';

beforeEach(function (): void {
    Carbon::setTestNow('2026-09-09 12:00:00');

    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->receptionist = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->receptionist->assignRole('receptionist');

    $this->patient = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->professional = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->professional->assignRole('professional');

    $this->room = Room::factory()->create(['clinic_id' => $this->clinic->id]);

    $this->higher = Equipment::factory()->create(['id' => RESERVED_HIGHER_ID, 'clinic_id' => $this->clinic->id, 'room_id' => null, 'name' => 'A Laser']);
    $this->lower = Equipment::factory()->create(['id' => RESERVED_LOWER_ID, 'clinic_id' => $this->clinic->id, 'room_id' => null, 'name' => 'B Ponteira']);
});

function reservedEquipmentProcedure(Equipment ...$equipment): Procedure
{
    /** @var TestCase $test */
    $test = test();

    $procedure = Procedure::factory()->create(['clinic_id' => $test->clinic->id, 'duration_minutes' => 60]);
    $procedure->professionals()->attach($test->professional->id);

    return EquipmentReservations::require($procedure, ...$equipment);
}

function reservedEquipmentAppointment(Procedure $procedure, AppointmentStatus $status = AppointmentStatus::Pending): Appointment
{
    /** @var TestCase $test */
    $test = test();

    $startsAt = Carbon::parse('2026-09-10 10:00:00', 'America/Sao_Paulo')->utc();

    $appointment = Appointment::factory()->create([
        'clinic_id' => $test->clinic->id,
        'client_id' => $test->patient->id,
        'professional_id' => $test->professional->id,
        'procedure_id' => $procedure->id,
        'room_id' => $test->room->id,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->copy()->addHour(),
        'status' => $status,
    ]);

    return EquipmentReservations::reserve($appointment, ...$procedure->equipment()->get()->all());
}

function postReservedEquipmentAppointment(Procedure $procedure): TestResponse
{
    /** @var TestCase $test */
    $test = test();

    Passport::actingAs($test->receptionist);

    return $test->postJson('/api/v1/appointments', [
        'client_id' => $test->patient->id,
        'professional_id' => $test->professional->id,
        'procedure_id' => $procedure->id,
        'room_id' => $test->room->id,
        'starts_at' => '2026-09-10T10:00:00',
    ]);
}

function putReservedEquipmentAppointment(Appointment $appointment, array $overrides = []): TestResponse
{
    /** @var TestCase $test */
    $test = test();

    Passport::actingAs($test->receptionist);

    return $test->putJson("/api/v1/appointments/{$appointment->id}", [
        'professional_id' => $test->professional->id,
        'procedure_id' => $appointment->procedure_id,
        'room_id' => $test->room->id,
        'starts_at' => '2026-09-10T10:00:00',
        ...$overrides,
    ]);
}

/**
 * @return list<array{old: list<string>, new: list<string>}>
 */
function reservedEquipmentLogEntries(string $appointmentId): array
{
    return Activity::query()
        ->where('subject_id', $appointmentId)
        ->orderBy('id')
        ->get()
        ->filter(fn (Activity $activity): bool => array_key_exists('equipment_ids', $activity->properties->get('attributes') ?? []))
        ->map(fn (Activity $activity): array => [
            'old' => $activity->properties['old']['equipment_ids'],
            'new' => $activity->properties['attributes']['equipment_ids'],
        ])
        ->values()
        ->all();
}

describe('equipamentos reservados na resposta do agendamento', function (): void {
    it('devolve equipment_ids em ordem por id, e nenhum equipment_id, ao criar o agendamento', function (bool $requiresEquipment, array $expected): void {
        $procedure = $requiresEquipment
            ? reservedEquipmentProcedure($this->higher, $this->lower)
            : reservedEquipmentProcedure();

        postReservedEquipmentAppointment($procedure)
            ->assertCreated()
            ->assertJsonPath('data.equipment_ids', $expected)
            ->assertJsonMissingPath('data.equipment_id');
    })->with([
        'procedimento com dois equipamentos' => [true, [RESERVED_LOWER_ID, RESERVED_HIGHER_ID]],
        'procedimento sem equipamento' => [false, []],
    ]);

    it('devolve equipment_ids em ordem por id, e nenhum equipment_id, na listagem, na edição e nas transições de status', function (Closure $request, string $path): void {
        $appointment = reservedEquipmentAppointment(reservedEquipmentProcedure($this->higher, $this->lower));

        Passport::actingAs($this->receptionist);

        $request($appointment)
            ->assertOk()
            ->assertJsonPath("{$path}.id", $appointment->id)
            ->assertJsonPath("{$path}.equipment_ids", [RESERVED_LOWER_ID, RESERVED_HIGHER_ID])
            ->assertJsonMissingPath("{$path}.equipment_id");
    })->with([
        'listagem' => [fn (Appointment $appointment) => test()->getJson('/api/v1/appointments?date=2026-09-10'), 'data.0'],
        'edição' => [fn (Appointment $appointment) => putReservedEquipmentAppointment($appointment, ['notes' => 'Trazer exames']), 'data'],
        'confirmação' => [fn (Appointment $appointment) => test()->patchJson("/api/v1/appointments/{$appointment->id}/confirm"), 'data'],
        'cancelamento' => [fn (Appointment $appointment) => test()->patchJson("/api/v1/appointments/{$appointment->id}/cancel", ['reason' => 'Cliente desistiu']), 'data'],
    ]);
});

describe('trilha de auditoria dos equipamentos reservados', function (): void {
    it('registra o conjunto reservado antigo e o novo, em ordem por id, quando ele muda', function (Closure $scenario, array $expected): void {
        $appointmentId = $scenario();

        expect(reservedEquipmentLogEntries($appointmentId))->toBe([$expected]);
    })->with([
        'criação com equipamentos' => [
            fn (): string => postReservedEquipmentAppointment(reservedEquipmentProcedure(test()->higher, test()->lower))
                ->assertCreated()
                ->json('data.id'),
            ['old' => [], 'new' => [RESERVED_LOWER_ID, RESERVED_HIGHER_ID]],
        ],
        'troca para procedimento com outros equipamentos' => [
            function (): string {
                $appointment = reservedEquipmentAppointment(reservedEquipmentProcedure(test()->higher));

                putReservedEquipmentAppointment($appointment, [
                    'procedure_id' => reservedEquipmentProcedure(test()->higher, test()->lower)->id,
                ])->assertOk();

                return $appointment->id;
            },
            ['old' => [RESERVED_HIGHER_ID], 'new' => [RESERVED_LOWER_ID, RESERVED_HIGHER_ID]],
        ],
        'edição idêntica depois de o procedimento passar a exigir equipamentos' => [
            function (): string {
                $procedure = reservedEquipmentProcedure();
                $appointment = reservedEquipmentAppointment($procedure);

                EquipmentReservations::require($procedure, test()->higher, test()->lower);

                putReservedEquipmentAppointment($appointment)->assertOk();

                return $appointment->id;
            },
            ['old' => [], 'new' => [RESERVED_LOWER_ID, RESERVED_HIGHER_ID]],
        ],
    ]);

    it('não registra mudança de equipamentos quando o conjunto reservado continua o mesmo', function (Closure $scenario): void {
        expect(reservedEquipmentLogEntries($scenario()))->toBe([]);
    })->with([
        'criação sem equipamento' => [
            fn (): string => postReservedEquipmentAppointment(reservedEquipmentProcedure())
                ->assertCreated()
                ->json('data.id'),
        ],
        'edição só do horário' => [
            function (): string {
                $appointment = reservedEquipmentAppointment(reservedEquipmentProcedure(test()->higher, test()->lower));

                putReservedEquipmentAppointment($appointment, ['starts_at' => '2026-09-10T14:00:00'])->assertOk();

                return $appointment->id;
            },
        ],
        'cancelamento' => [
            function (): string {
                $appointment = reservedEquipmentAppointment(reservedEquipmentProcedure(test()->higher, test()->lower));

                Passport::actingAs(test()->receptionist);
                test()->patchJson("/api/v1/appointments/{$appointment->id}/cancel", ['reason' => 'Cliente desistiu'])->assertOk();

                return $appointment->id;
            },
        ],
    ]);

    it('deixa a mudança de equipamentos fora do feed de atividade do painel', function (): void {
        $admin = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
        $admin->assignRole('admin');

        postReservedEquipmentAppointment(reservedEquipmentProcedure($this->higher, $this->lower))->assertCreated();

        Passport::actingAs($admin);

        expect(array_column($this->getJson('/api/v1/dashboard/activity')->assertOk()->json('data'), 'action'))
            ->toBe(['created']);
    });
});
