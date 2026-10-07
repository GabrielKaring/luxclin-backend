<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Equipment;
use App\Models\Procedure;
use App\Models\Room;
use App\Models\User;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use App\Repositories\Contracts\MaintenanceWindowRepositoryInterface;
use App\Repositories\Eloquent\AppointmentRepository;
use App\Repositories\Eloquent\MaintenanceWindowRepository;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\EquipmentReservations;
use Tests\TestCase;

uses(DatabaseTruncation::class);

const APPOINTMENT_ROW_LOCK_TIMEZONE = 'America/Sao_Paulo';
const APPOINTMENT_ROW_LOCK_NOT_AVAILABLE = '55P03';

function appointmentRowLockMember(Clinic $clinic, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

function appointmentRowLockRivalOnRow(string $table, string $id): ?string
{
    try {
        DB::connection('concurrent')->transaction(
            fn ($rival) => $rival->table($table)->where('id', $id)->lock('for update nowait')->first()
        );

        return null;
    } catch (QueryException $e) {
        return (string) ($e->errorInfo[0] ?? $e->getCode());
    }
}

/**
 * @param  array<string, mixed>  $changes
 */
function appointmentRowLockRivalWrites(string $id, array $changes): ?string
{
    try {
        DB::connection('concurrent')->statement("set lock_timeout = '200ms'");
        DB::connection('concurrent')->table('appointments')->where('id', $id)->update($changes);

        return null;
    } catch (QueryException $e) {
        return (string) ($e->errorInfo[0] ?? $e->getCode());
    }
}

function appointmentRowLockRivalAfterFirstRead(stdClass $outcome, Closure $rival): void
{
    app()->bind(AppointmentRepositoryInterface::class, fn () => new class($outcome, $rival) extends AppointmentRepository
    {
        public function __construct(private readonly stdClass $outcome, private readonly Closure $rival) {}

        public function findForClinic(string $clinicId, string $id, bool $lock = false): ?Appointment
        {
            $found = parent::findForClinic($clinicId, $id, $lock);

            if (! $this->outcome->acted) {
                $this->outcome->acted = true;
                ($this->rival)();
            }

            return $found;
        }
    });
}

function appointmentRowLockRivalWhileWriting(stdClass $outcome, Closure $rival): void
{
    app()->bind(AppointmentRepositoryInterface::class, fn () => new class($outcome, $rival) extends AppointmentRepository
    {
        public function __construct(private readonly stdClass $outcome, private readonly Closure $rival) {}

        public function update(Appointment $appointment, array $data, ?array $equipmentIds = null): Appointment
        {
            $this->outcome->rivalError = ($this->rival)($appointment->id);

            return parent::update($appointment, $data, $equipmentIds);
        }
    });
}

function appointmentRowLockRoomsWhileCheckingMaintenance(stdClass $outcome, Closure $rooms): void
{
    app()->bind(MaintenanceWindowRepositoryInterface::class, fn () => new class($outcome, $rooms) extends MaintenanceWindowRepository
    {
        public function __construct(private readonly stdClass $outcome, private readonly Closure $rooms) {}

        public function overlaps(string $clinicId, string $maintainableType, string $maintainableId, CarbonInterface $from, CarbonInterface $to): bool
        {
            $this->outcome->rivalErrors ??= array_map(
                fn (string $roomId): ?string => appointmentRowLockRivalOnRow('rooms', $roomId),
                ($this->rooms)(),
            );

            return parent::overlaps($clinicId, $maintainableType, $maintainableId, $from, $to);
        }
    });
}

function appointmentRowLockEdit(TestCase $test, Room $room): TestResponse
{
    Passport::actingAs($test->receptionist);

    return $test->putJson("/api/v1/appointments/{$test->booked->id}", [
        'professional_id' => $test->professional->id,
        'procedure_id' => $test->procedure->id,
        'room_id' => $room->id,
        'starts_at' => '2026-09-10T14:00:00',
    ]);
}

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('O FOR UPDATE só serializa de verdade no PostgreSQL.');
    }

    config(['database.connections.concurrent' => config('database.connections.pgsql')]);

    Carbon::setTestNow(Carbon::parse('2026-09-09 09:00:00', APPOINTMENT_ROW_LOCK_TIMEZONE)->utc());

    $this->clinic = Clinic::factory()->create(['timezone' => APPOINTMENT_ROW_LOCK_TIMEZONE]);
    $this->receptionist = appointmentRowLockMember($this->clinic, 'receptionist');
    $this->client = appointmentRowLockMember($this->clinic, 'client');
    $this->professional = appointmentRowLockMember($this->clinic, 'professional');
    $this->room = Room::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->otherRoom = Room::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->targetRoom = Room::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->equipment = Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'room_id' => null]);
    $this->procedure = EquipmentReservations::require(Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'duration_minutes' => 60,
    ]), $this->equipment);
    $this->procedure->professionals()->attach($this->professional->id);

    $this->booked = EquipmentReservations::reserve(Appointment::factory()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->procedure->id,
        'room_id' => $this->room->id,
        'starts_at' => Carbon::parse('2026-09-10 10:00:00', APPOINTMENT_ROW_LOCK_TIMEZONE)->utc(),
        'ends_at' => Carbon::parse('2026-09-10 11:00:00', APPOINTMENT_ROW_LOCK_TIMEZONE)->utc(),
        'status' => AppointmentStatus::Pending,
    ]), $this->equipment);
});

afterEach(function (): void {
    DB::setDefaultConnection('pgsql');

    if (DB::getDriverName() === 'pgsql') {
        while (DB::connection()->transactionLevel() > 0) {
            DB::connection()->rollBack();
        }

        if (array_key_exists('concurrent', DB::getConnections())) {
            while (DB::connection('concurrent')->transactionLevel() > 0) {
                DB::connection('concurrent')->rollBack();
            }

            DB::purge('concurrent');
        }

        $this->truncateTablesForAllConnections();
    }
});

it('recusa a edição e preserva o cancelamento gravado entre a primeira leitura e a trava, sem deixar transação aberta', function (): void {
    $outcome = new stdClass;
    $outcome->acted = false;

    appointmentRowLockRivalAfterFirstRead($outcome, fn () => DB::connection('concurrent')->table('appointments')
        ->where('id', $this->booked->id)
        ->update([
            'status' => AppointmentStatus::Cancelled->value,
            'cancelled_at' => now(),
            'cancellation_reason' => 'Cliente desistiu',
        ]));

    appointmentRowLockEdit($this, $this->otherRoom)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('details.status.0', 'Agendamento cancelado não pode ser editado.');

    $stored = $this->booked->fresh();

    expect($stored->status)->toBe(AppointmentStatus::Cancelled)
        ->and($stored->room_id)->toBe($this->room->id)
        ->and($stored->starts_at->eq($this->booked->starts_at))->toBeTrue()
        ->and(DB::transactionLevel())->toBe(0);
});

it('trava a linha do agendamento da leitura até a gravação, barrando a mudança de status concorrente', function (Closure $send, array $rivalChanges, AppointmentStatus $expected): void {
    $outcome = new stdClass;
    $outcome->rivalError = null;

    appointmentRowLockRivalWhileWriting($outcome, fn (string $id): ?string => appointmentRowLockRivalWrites($id, $rivalChanges));

    $send($this)->assertOk();

    $stored = $this->booked->fresh();

    expect($outcome->rivalError)->toBe(APPOINTMENT_ROW_LOCK_NOT_AVAILABLE)
        ->and($stored->status)->toBe($expected);

    if ($expected !== AppointmentStatus::Cancelled) {
        expect($stored->cancelled_at)->toBeNull();
    }
})->with([
    'check-in contra cancelamento' => [
        function (TestCase $test): TestResponse {
            Passport::actingAs($test->receptionist);

            return $test->patchJson("/api/v1/appointments/{$test->booked->id}/check-in");
        },
        ['status' => 'cancelled', 'cancelled_at' => '2026-09-09 12:00:00'],
        AppointmentStatus::InProgress,
    ],
    'cancelamento contra check-in' => [
        function (TestCase $test): TestResponse {
            Passport::actingAs($test->receptionist);

            return $test->patchJson("/api/v1/appointments/{$test->booked->id}/cancel", ['reason' => 'Cliente desistiu']);
        },
        ['status' => 'in_progress'],
        AppointmentStatus::Cancelled,
    ],
    'confirmação contra cancelamento' => [
        function (TestCase $test): TestResponse {
            Passport::actingAs($test->receptionist);

            return $test->patchJson("/api/v1/appointments/{$test->booked->id}/confirm");
        },
        ['status' => 'cancelled', 'cancelled_at' => '2026-09-09 12:00:00'],
        AppointmentStatus::Confirmed,
    ],
    'falta contra check-in' => [
        function (TestCase $test): TestResponse {
            Carbon::setTestNow(Carbon::parse('2026-09-10 10:30:00', APPOINTMENT_ROW_LOCK_TIMEZONE)->utc());
            Passport::actingAs($test->receptionist);

            return $test->patchJson("/api/v1/appointments/{$test->booked->id}/no-show");
        },
        ['status' => 'in_progress'],
        AppointmentStatus::NoShow,
    ],
    'edição contra cancelamento' => [
        fn (TestCase $test): TestResponse => appointmentRowLockEdit($test, $test->otherRoom),
        ['status' => 'cancelled', 'cancelled_at' => '2026-09-09 12:00:00'],
        AppointmentStatus::Pending,
    ],
]);

it('trava a sala em que o agendamento está no momento da edição, e não a lida antes, quando outra edição o move no meio do caminho', function (): void {
    $outcome = new stdClass;
    $outcome->acted = false;
    $outcome->rivalErrors = null;

    appointmentRowLockRivalAfterFirstRead($outcome, fn () => DB::connection('concurrent')->table('appointments')
        ->where('id', $this->booked->id)
        ->update(['room_id' => $this->otherRoom->id]));

    appointmentRowLockRoomsWhileCheckingMaintenance($outcome, fn (): array => [
        'sala lida antes' => $this->room->id,
        'sala atual' => $this->otherRoom->id,
        'sala nova' => $this->targetRoom->id,
    ]);

    appointmentRowLockEdit($this, $this->targetRoom)->assertOk();

    expect($outcome->rivalErrors)->toBe([
        'sala lida antes' => null,
        'sala atual' => APPOINTMENT_ROW_LOCK_NOT_AVAILABLE,
        'sala nova' => APPOINTMENT_ROW_LOCK_NOT_AVAILABLE,
    ])->and($this->booked->fresh()->room_id)->toBe($this->targetRoom->id);
});
