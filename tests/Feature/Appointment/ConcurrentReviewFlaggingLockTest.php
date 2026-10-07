<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\Weekday;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\Room;
use App\Models\User;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use App\Repositories\Eloquent\AppointmentRepository;
use Carbon\CarbonInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

uses(DatabaseTruncation::class);

const CONCURRENT_FLAGGING_TIMEZONE = 'America/Sao_Paulo';
const CONCURRENT_FLAGGING_LOCK_NOT_AVAILABLE = '55P03';

function concurrentFlaggingMember(Clinic $clinic, string $role, array $attributes = []): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['is_active' => true, ...$attributes, 'clinic_id' => $clinic->id]);
    $user->assignRole($role);

    return $user;
}

function concurrentFlaggingAppointment(TestCase $test, string $localStart, AppointmentStatus $status): Appointment
{
    $start = Carbon::parse($localStart, CONCURRENT_FLAGGING_TIMEZONE)->utc();

    return Appointment::factory()->create([
        'clinic_id' => $test->clinic->id,
        'client_id' => $test->client->id,
        'professional_id' => $test->professional->id,
        'procedure_id' => $test->procedure->id,
        'room_id' => $test->room->id,
        'equipment_id' => null,
        'starts_at' => $start,
        'ends_at' => $start->copy()->addHour(),
        'status' => $status,
        'review_reason' => null,
    ]);
}

function concurrentFlaggingRow(Appointment $appointment): object
{
    return DB::table('appointments')->where('id', $appointment->id)->first(['status', 'review_reason']);
}

/**
 * @param  array<string, mixed>  $changes
 */
function concurrentFlaggingRivalWrites(string $id, array $changes): ?string
{
    try {
        DB::connection('concurrent')->statement("set lock_timeout = '200ms'");
        DB::connection('concurrent')->table('appointments')->where('id', $id)->update($changes);

        return null;
    } catch (QueryException $e) {
        return (string) ($e->errorInfo[0] ?? $e->getCode());
    }
}

function concurrentFlaggingRivalOnUser(string $id, string $mode): ?string
{
    try {
        DB::connection('concurrent')->transaction(
            fn ($rival) => $rival->table('users')->where('id', $id)->lock("{$mode} nowait")->first()
        );

        return null;
    } catch (QueryException $e) {
        return (string) ($e->errorInfo[0] ?? $e->getCode());
    }
}

function concurrentFlaggingCloseSaturday(TestCase $test): TestResponse
{
    Passport::actingAs($test->admin);

    return $test->putJson('/api/v1/clinic/settings', ['business_hours' => array_map(
        fn (Weekday $day): array => $day === Weekday::Saturday
            ? ['weekday' => $day->value, 'is_open' => false, 'opening_time' => null, 'closing_time' => null]
            : ['weekday' => $day->value, 'is_open' => true, 'opening_time' => '08:00', 'closing_time' => '18:00'],
        Weekday::cases(),
    )]);
}

function concurrentFlaggingRoomMaintenance(TestCase $test): TestResponse
{
    Passport::actingAs($test->admin);

    return $test->postJson('/api/v1/maintenance-windows', [
        'maintainable_type' => 'room',
        'maintainable_id' => $test->room->id,
        'starts_at' => '2026-09-12 08:00:00',
        'ends_at' => '2026-09-12 18:00:00',
        'notes' => 'Troca da lâmpada do laser.',
    ]);
}

function concurrentFlaggingProfessionalBecomesAdmin(TestCase $test): TestResponse
{
    Passport::actingAs($test->admin);

    return $test->putJson("/api/v1/users/{$test->professional->id}", [
        'name' => $test->professional->name,
        'role' => 'admin',
        'is_active' => true,
    ]);
}

function concurrentFlaggingRepository(stdClass $outcome): void
{
    app()->bind(AppointmentRepositoryInterface::class, fn () => new class($outcome) extends AppointmentRepository
    {
        public function __construct(private readonly stdClass $outcome) {}

        public function openStartingAfter(string $clinicId, CarbonInterface $moment): Collection
        {
            $found = parent::openStartingAfter($clinicId, $moment);

            if ($this->outcome->afterFirstRead !== null) {
                ($this->outcome->afterFirstRead)();
                $this->outcome->afterFirstRead = null;
            }

            return $found;
        }

        public function lockStillOpen(string $clinicId, array $ids): Collection
        {
            $this->probeProfessional();

            return parent::lockStillOpen($clinicId, $ids);
        }

        public function openForProfessionalStartingAfter(string $clinicId, string $professionalId, CarbonInterface $moment): Collection
        {
            $this->probeProfessional();

            return parent::openForProfessionalStartingAfter($clinicId, $professionalId, $moment);
        }

        public function update(Appointment $appointment, array $data, ?array $equipmentIds = null): Appointment
        {
            if ($this->outcome->whileWriting !== null) {
                $this->outcome->rivalError = ($this->outcome->whileWriting)($appointment->id);
                $this->outcome->whileWriting = null;
            }

            return parent::update($appointment, $data, $equipmentIds);
        }

        private function probeProfessional(): void
        {
            if ($this->outcome->professionalId !== null) {
                $this->outcome->professionalRivals = [
                    'for update' => concurrentFlaggingRivalOnUser($this->outcome->professionalId, 'for update'),
                    'for key share' => concurrentFlaggingRivalOnUser($this->outcome->professionalId, 'for key share'),
                ];
                $this->outcome->professionalId = null;
            }
        }
    });
}

function concurrentFlaggingOutcome(): stdClass
{
    $outcome = new stdClass;
    $outcome->afterFirstRead = null;
    $outcome->whileWriting = null;
    $outcome->rivalError = 'rival não agiu';
    $outcome->professionalId = null;
    $outcome->professionalRivals = 'rival não agiu';

    return $outcome;
}

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('O FOR UPDATE só serializa de verdade no PostgreSQL.');
    }

    config(['database.connections.concurrent' => config('database.connections.pgsql')]);

    Carbon::setTestNow(Carbon::parse('2026-09-09 09:00:00', CONCURRENT_FLAGGING_TIMEZONE)->utc());
    Notification::fake();

    $this->clinic = Clinic::factory()->create([
        'timezone' => CONCURRENT_FLAGGING_TIMEZONE,
        'opening_time' => '08:00',
        'closing_time' => '18:00',
    ]);
    $this->admin = concurrentFlaggingMember($this->clinic, 'admin');
    $this->client = concurrentFlaggingMember($this->clinic, 'client');
    $this->professional = concurrentFlaggingMember($this->clinic, 'professional', ['name' => 'Ana Lima']);
    $this->room = Room::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Sala 4']);
    $this->procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'duration_minutes' => 60,
        'equipment_id' => null,
    ]);
    $this->procedure->professionals()->attach($this->professional->id);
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

it('segura a linha do agendamento do portal da leitura até o cancelamento, sem deixar um check-in concorrente ser sobrescrito', function (): void {
    $booked = concurrentFlaggingAppointment($this, '2026-09-12 10:00:00', AppointmentStatus::Confirmed);
    $outcome = concurrentFlaggingOutcome();
    $outcome->whileWriting = fn (string $id): ?string => concurrentFlaggingRivalWrites($id, ['status' => AppointmentStatus::InProgress->value]);
    concurrentFlaggingRepository($outcome);

    Passport::actingAs($this->client);

    $this->patchJson("/api/v1/portal/appointments/{$booked->id}/cancel")
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');

    expect($outcome->rivalError)->toBe(CONCURRENT_FLAGGING_LOCK_NOT_AVAILABLE)
        ->and(concurrentFlaggingRow($booked)->status)->toBe(AppointmentStatus::Cancelled->value)
        ->and(DB::transactionLevel())->toBe(0);
});

it('não marca pela mudança de funcionamento o agendamento que outra transação tirou do caso entre a varredura e a trava', function (array $rivalChanges, object $expected): void {
    $moved = concurrentFlaggingAppointment($this, '2026-09-12 10:00:00', AppointmentStatus::Confirmed);
    $other = concurrentFlaggingAppointment($this, '2026-09-12 14:00:00', AppointmentStatus::Confirmed);
    $outcome = concurrentFlaggingOutcome();
    $outcome->afterFirstRead = fn () => DB::connection('concurrent')->table('appointments')
        ->where('id', $moved->id)
        ->update($rivalChanges);
    concurrentFlaggingRepository($outcome);

    concurrentFlaggingCloseSaturday($this)
        ->assertOk()
        ->assertJsonPath('data.flagged_for_review', [['weekday' => Weekday::Saturday->value, 'count' => 1]]);

    expect(concurrentFlaggingRow($moved))->toEqual($expected)
        ->and(concurrentFlaggingRow($other)->status)->toBe(AppointmentStatus::Pending->value)
        ->and(concurrentFlaggingRow($other)->review_reason)->not->toBeNull();
})->with([
    'cancelado' => [
        ['status' => AppointmentStatus::Cancelled->value, 'cancelled_at' => '2026-09-09 12:00:00'],
        (object) ['status' => AppointmentStatus::Cancelled->value, 'review_reason' => null],
    ],
    'remarcado para dia atendido' => [
        ['starts_at' => '2026-09-14 13:00:00', 'ends_at' => '2026-09-14 14:00:00'],
        (object) ['status' => AppointmentStatus::Confirmed->value, 'review_reason' => null],
    ],
]);

it('mantém travada a linha que está sendo marcada para revisão, barrando o cancelamento concorrente', function (Closure $send): void {
    $booked = concurrentFlaggingAppointment($this, '2026-09-12 10:00:00', AppointmentStatus::Confirmed);
    $outcome = concurrentFlaggingOutcome();
    $outcome->whileWriting = fn (string $id): ?string => concurrentFlaggingRivalWrites($id, [
        'status' => AppointmentStatus::Cancelled->value,
        'cancelled_at' => '2026-09-09 12:00:00',
    ]);
    concurrentFlaggingRepository($outcome);

    expect($send($this)->isSuccessful())->toBeTrue()
        ->and($outcome->rivalError)->toBe(CONCURRENT_FLAGGING_LOCK_NOT_AVAILABLE)
        ->and(concurrentFlaggingRow($booked)->status)->toBe(AppointmentStatus::Pending->value)
        ->and(concurrentFlaggingRow($booked)->review_reason)->not->toBeNull();
})->with([
    'funcionamento da clínica' => [fn (TestCase $test): TestResponse => concurrentFlaggingCloseSaturday($test)],
    'manutenção da sala' => [fn (TestCase $test): TestResponse => concurrentFlaggingRoomMaintenance($test)],
    'profissional que vira admin' => [fn (TestCase $test): TestResponse => concurrentFlaggingProfessionalBecomesAdmin($test)],
]);

it('trava o profissional contra quem agenda, sem barrar quem só aponta para ele, antes de travar os agendamentos dele para a marcação', function (Closure $send): void {
    concurrentFlaggingAppointment($this, '2026-09-12 10:00:00', AppointmentStatus::Confirmed);
    $outcome = concurrentFlaggingOutcome();
    $outcome->professionalId = $this->professional->id;
    concurrentFlaggingRepository($outcome);

    $send($this)->assertOk();

    expect($outcome->professionalRivals)->toBe([
        'for update' => CONCURRENT_FLAGGING_LOCK_NOT_AVAILABLE,
        'for key share' => null,
    ]);
})->with([
    'funcionamento da clínica' => [fn (TestCase $test): TestResponse => concurrentFlaggingCloseSaturday($test)],
    'profissional que vira admin' => [fn (TestCase $test): TestResponse => concurrentFlaggingProfessionalBecomesAdmin($test)],
]);

it('trava profissionais e agendamentos marcados para revisão em ordem de id, para duas marcações não se travarem em cruz', function (Closure $send, array $expected): void {
    concurrentFlaggingAppointment($this, '2026-09-12 10:00:00', AppointmentStatus::Confirmed);
    concurrentFlaggingAppointment($this, '2026-09-12 14:00:00', AppointmentStatus::Confirmed);

    $locks = [];

    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        if (preg_match('/ for (no key )?update$/', $query->sql) && preg_match('/from "(users|appointments)"/', $query->sql, $table)) {
            $locks[] = [$table[1], str_contains($query->sql, 'order by "id" asc')];
        }
    });

    expect($send($this)->isSuccessful())->toBeTrue()
        ->and($locks)->toBe($expected);
})->with([
    'funcionamento da clínica' => [
        fn (TestCase $test): TestResponse => concurrentFlaggingCloseSaturday($test),
        [['users', true], ['appointments', true]],
    ],
    'manutenção da sala' => [
        fn (TestCase $test): TestResponse => concurrentFlaggingRoomMaintenance($test),
        [['appointments', true]],
    ],
    'profissional desativado' => [
        function (TestCase $test): TestResponse {
            Passport::actingAs($test->admin);

            return $test->putJson("/api/v1/users/{$test->professional->id}", [
                'name' => $test->professional->name,
                'role' => 'professional',
                'is_active' => false,
            ]);
        },
        [['users', true], ['users', true], ['appointments', true]],
    ],
]);
