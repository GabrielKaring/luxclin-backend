<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\ProfessionalAbsence;
use App\Models\Room;
use App\Models\User;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use App\Repositories\Contracts\ProfessionalAbsenceRepositoryInterface;
use App\Repositories\Eloquent\AppointmentRepository;
use App\Repositories\Eloquent\ProfessionalAbsenceRepository;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

uses(DatabaseTruncation::class);

const SCHEDULE_LOCK_TIMEZONE = 'America/Sao_Paulo';
const SCHEDULE_LOCK_NOT_AVAILABLE = '55P03';

function scheduleLockMember(Clinic $clinic, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

function rivalLockOnProfessional(string $professionalId): ?string
{
    try {
        DB::connection('concurrent')->transaction(
            fn ($rival) => $rival->table('users')->where('id', $professionalId)->lock('for update nowait')->first()
        );

        return null;
    } catch (QueryException $e) {
        return (string) ($e->errorInfo[0] ?? $e->getCode());
    }
}

function rivalLocksWhileCheckingAppointments(stdClass $outcome): void
{
    app()->bind(AppointmentRepositoryInterface::class, fn () => new class($outcome) extends AppointmentRepository
    {
        public function __construct(private readonly stdClass $outcome) {}

        public function countOpenForProfessionalOverlapping(string $clinicId, string $professionalId, CarbonInterface $from, CarbonInterface $to): int
        {
            $this->outcome->rivalError = rivalLockOnProfessional($professionalId);

            return parent::countOpenForProfessionalOverlapping($clinicId, $professionalId, $from, $to);
        }
    });
}

function rivalLocksWhileCheckingAbsences(stdClass $outcome): void
{
    app()->bind(ProfessionalAbsenceRepositoryInterface::class, fn () => new class($outcome) extends ProfessionalAbsenceRepository
    {
        public function __construct(private readonly stdClass $outcome) {}

        public function overlapsForProfessional(string $clinicId, string $professionalId, CarbonInterface $from, CarbonInterface $to, ?string $ignoreId = null): bool
        {
            $this->outcome->rivalError = rivalLockOnProfessional($professionalId);

            return parent::overlapsForProfessional($clinicId, $professionalId, $from, $to, $ignoreId);
        }
    });
}

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('O FOR UPDATE só serializa de verdade no PostgreSQL.');
    }

    config(['database.connections.concurrent' => config('database.connections.pgsql')]);

    Carbon::setTestNow(Carbon::parse('2026-09-09 09:00:00', SCHEDULE_LOCK_TIMEZONE)->utc());

    $this->clinic = Clinic::factory()->create(['timezone' => SCHEDULE_LOCK_TIMEZONE]);
    $this->admin = scheduleLockMember($this->clinic, 'admin');
    $this->receptionist = scheduleLockMember($this->clinic, 'receptionist');
    $this->client = scheduleLockMember($this->clinic, 'client');
    $this->professional = scheduleLockMember($this->clinic, 'professional');
    $this->room = Room::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'duration_minutes' => 60,
        'equipment_id' => null,
        'available_online' => true,
    ]);
    $this->procedure->professionals()->attach($this->professional->id);
});

afterEach(function (): void {
    if (DB::getDriverName() === 'pgsql') {
        $this->truncateTablesForAllConnections();
    }
});

it('mantém a linha do profissional travada enquanto confere a agenda, barrando quem disputa o mesmo profissional', function (Closure $race, Closure $send, int $status): void {
    $outcome = new stdClass;
    $outcome->rivalError = 'não conferiu';

    $race($outcome);

    $send($this)->assertStatus($status);

    expect($outcome->rivalError)->toBe(SCHEDULE_LOCK_NOT_AVAILABLE);
})->with([
    'ausência criada' => [
        fn (stdClass $outcome) => rivalLocksWhileCheckingAppointments($outcome),
        function (TestCase $test): TestResponse {
            Passport::actingAs($test->admin);

            return $test->postJson("/api/v1/professionals/{$test->professional->id}/absences", [
                'starts_at' => '2026-09-12 08:00:00',
                'ends_at' => '2026-09-12 18:00:00',
            ]);
        },
        201,
    ],
    'ausência alterada' => [
        fn (stdClass $outcome) => rivalLocksWhileCheckingAppointments($outcome),
        function (TestCase $test): TestResponse {
            $absence = ProfessionalAbsence::factory()->create([
                'clinic_id' => $test->clinic->id,
                'user_id' => $test->professional->id,
                'starts_at' => Carbon::parse('2026-09-12 08:00:00', SCHEDULE_LOCK_TIMEZONE)->utc(),
                'ends_at' => Carbon::parse('2026-09-12 18:00:00', SCHEDULE_LOCK_TIMEZONE)->utc(),
            ]);

            Passport::actingAs($test->admin);

            return $test->putJson("/api/v1/professionals/{$test->professional->id}/absences/{$absence->id}", [
                'starts_at' => '2026-09-13 08:00:00',
                'ends_at' => '2026-09-13 18:00:00',
            ]);
        },
        200,
    ],
    'agendamento pela recepção' => [
        fn (stdClass $outcome) => rivalLocksWhileCheckingAbsences($outcome),
        function (TestCase $test): TestResponse {
            Passport::actingAs($test->receptionist);

            return $test->postJson('/api/v1/appointments', [
                'client_id' => $test->client->id,
                'professional_id' => $test->professional->id,
                'procedure_id' => $test->procedure->id,
                'room_id' => $test->room->id,
                'starts_at' => '2026-09-10T10:00:00',
            ]);
        },
        201,
    ],
    'agendamento pelo portal' => [
        fn (stdClass $outcome) => rivalLocksWhileCheckingAbsences($outcome),
        function (TestCase $test): TestResponse {
            Passport::actingAs($test->client);

            return $test->postJson('/api/v1/portal/appointments', [
                'professional_id' => $test->professional->id,
                'procedure_id' => $test->procedure->id,
                'starts_at' => '2026-09-10T10:00:00',
            ]);
        },
        201,
    ],
]);
