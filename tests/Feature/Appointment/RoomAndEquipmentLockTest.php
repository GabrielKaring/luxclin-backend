<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Equipment;
use App\Models\MaintenanceWindow;
use App\Models\Procedure;
use App\Models\Room;
use App\Models\User;
use App\Repositories\Contracts\EquipmentRepositoryInterface;
use App\Repositories\Contracts\MaintenanceWindowRepositoryInterface;
use App\Repositories\Contracts\ProfessionalAbsenceRepositoryInterface;
use App\Repositories\Eloquent\EquipmentRepository;
use App\Repositories\Eloquent\MaintenanceWindowRepository;
use App\Repositories\Eloquent\ProfessionalAbsenceRepository;
use App\Services\Resource\EquipmentService;
use Carbon\CarbonInterface;
use Illuminate\Database\Events\QueryExecuted;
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

const RESOURCE_LOCK_TIMEZONE = 'America/Sao_Paulo';
const RESOURCE_LOCK_NOT_AVAILABLE = '55P03';

function resourceLockMember(Clinic $clinic, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

function rivalLockOnRow(string $table, string $id): ?string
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
 * @param  array<string, array{0: string, 1: string}>  $rows
 * @return array<string, string|null>
 */
function rivalLocksOnRows(array $rows): array
{
    return array_map(fn (array $row): ?string => rivalLockOnRow(...$row), $rows);
}

function rivalLocksWhileCheckingMaintenance(stdClass $outcome, Closure $rows): void
{
    app()->bind(MaintenanceWindowRepositoryInterface::class, fn () => new class($outcome, $rows) extends MaintenanceWindowRepository
    {
        public function __construct(private readonly stdClass $outcome, private readonly Closure $rows) {}

        public function overlaps(string $clinicId, string $maintainableType, string $maintainableId, CarbonInterface $from, CarbonInterface $to): bool
        {
            $this->outcome->rivalErrors ??= rivalLocksOnRows(($this->rows)());

            return parent::overlaps($clinicId, $maintainableType, $maintainableId, $from, $to);
        }
    });
}

function rivalLocksWhileWritingMaintenance(stdClass $outcome, Closure $rows): void
{
    app()->bind(MaintenanceWindowRepositoryInterface::class, fn () => new class($outcome, $rows) extends MaintenanceWindowRepository
    {
        public function __construct(private readonly stdClass $outcome, private readonly Closure $rows) {}

        public function create(array $data): MaintenanceWindow
        {
            $this->outcome->rivalErrors = rivalLocksOnRows(($this->rows)());

            return parent::create($data);
        }

        public function update(MaintenanceWindow $window, array $data): MaintenanceWindow
        {
            $this->outcome->rivalErrors = rivalLocksOnRows(($this->rows)());

            return parent::update($window, $data);
        }
    });
}

function rivalLocksWhileWritingEquipment(stdClass $outcome, Closure $rows): void
{
    app()->bind(EquipmentRepositoryInterface::class, fn () => new class($outcome, $rows) extends EquipmentRepository
    {
        public function __construct(private readonly stdClass $outcome, private readonly Closure $rows) {}

        public function update(Equipment $equipment, array $data): Equipment
        {
            $this->outcome->rivalErrors = rivalLocksOnRows(($this->rows)());

            return parent::update($equipment, $data);
        }
    });
}

function rivalMovesEquipmentAfterFirstRead(stdClass $outcome, Closure $move, Closure $rows): void
{
    app()->bind(EquipmentRepositoryInterface::class, fn () => new class($outcome, $move, $rows) extends EquipmentRepository
    {
        public function __construct(private readonly stdClass $outcome, private readonly Closure $move, private readonly Closure $rows) {}

        public function findForClinic(string $clinicId, string $id): ?Equipment
        {
            $found = parent::findForClinic($clinicId, $id);

            if (! $this->outcome->moved) {
                $this->outcome->moved = true;
                ($this->move)();
            }

            return $found;
        }

        public function update(Equipment $equipment, array $data): Equipment
        {
            $this->outcome->rivalErrors = rivalLocksOnRows(($this->rows)());

            return parent::update($equipment, $data);
        }
    });
}

function rivalMovesEquipment(User $admin, Equipment $equipment, Room $to): ?string
{
    $default = DB::getDefaultConnection();

    DB::connection('concurrent')->statement("set lock_timeout = '200ms'");
    DB::setDefaultConnection('concurrent');

    try {
        app(EquipmentService::class)->update(
            $admin,
            Equipment::on('concurrent')->findOrFail($equipment->id),
            $equipment->name,
            $equipment->model,
            $equipment->serial_number,
            $to->id,
        );

        return null;
    } catch (QueryException $e) {
        return (string) ($e->errorInfo[0] ?? $e->getCode());
    } finally {
        DB::setDefaultConnection($default);
    }
}

function rivalMovesEquipmentWhileCheckingAbsence(stdClass $outcome, Closure $move): void
{
    app()->bind(ProfessionalAbsenceRepositoryInterface::class, fn () => new class($outcome, $move) extends ProfessionalAbsenceRepository
    {
        public function __construct(private readonly stdClass $outcome, private readonly Closure $move) {}

        public function overlapsForProfessional(string $clinicId, string $professionalId, CarbonInterface $from, CarbonInterface $to, ?string $ignoreId = null): bool
        {
            if (! $this->outcome->moved) {
                $this->outcome->moved = true;
                $this->outcome->rivalError = ($this->move)();
            }

            return parent::overlapsForProfessional($clinicId, $professionalId, $from, $to, $ignoreId);
        }
    });
}

function resourceLockBookedAppointment(TestCase $test, Room $room): Appointment
{
    return EquipmentReservations::reserve(Appointment::factory()->create([
        'clinic_id' => $test->clinic->id,
        'client_id' => $test->client->id,
        'professional_id' => $test->professional->id,
        'procedure_id' => $test->procedure->id,
        'room_id' => $room->id,
        'starts_at' => Carbon::parse('2026-09-10 10:00:00', RESOURCE_LOCK_TIMEZONE)->utc(),
        'ends_at' => Carbon::parse('2026-09-10 11:00:00', RESOURCE_LOCK_TIMEZONE)->utc(),
        'status' => AppointmentStatus::Pending,
    ]), $test->equipment);
}

function resourceLockWindow(TestCase $test, string $type, string $id): MaintenanceWindow
{
    return MaintenanceWindow::factory()->create([
        'clinic_id' => $test->clinic->id,
        'maintainable_type' => $type,
        'maintainable_id' => $id,
        'starts_at' => Carbon::parse('2026-09-12 08:00:00', RESOURCE_LOCK_TIMEZONE)->utc(),
        'ends_at' => Carbon::parse('2026-09-12 18:00:00', RESOURCE_LOCK_TIMEZONE)->utc(),
    ]);
}

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('O FOR UPDATE só serializa de verdade no PostgreSQL.');
    }

    config(['database.connections.concurrent' => config('database.connections.pgsql')]);

    Carbon::setTestNow(Carbon::parse('2026-09-09 09:00:00', RESOURCE_LOCK_TIMEZONE)->utc());

    $this->clinic = Clinic::factory()->create(['timezone' => RESOURCE_LOCK_TIMEZONE]);
    $this->admin = resourceLockMember($this->clinic, 'admin');
    $this->receptionist = resourceLockMember($this->clinic, 'receptionist');
    $this->client = resourceLockMember($this->clinic, 'client');
    $this->professional = resourceLockMember($this->clinic, 'professional');
    $this->room = Room::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->otherRoom = Room::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->equipment = Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'room_id' => null]);
    $this->procedure = EquipmentReservations::require(Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'duration_minutes' => 60,
    ]), $this->equipment);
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

it('mantém travadas a sala e o equipamento do agendamento enquanto confere a manutenção deles', function (Closure $send, Closure $rows, int $status): void {
    $outcome = new stdClass;
    $outcome->rivalErrors = null;

    rivalLocksWhileCheckingMaintenance($outcome, fn (): array => $rows($this));

    $send($this)->assertStatus($status);

    expect($outcome->rivalErrors)->toBe(array_fill_keys(array_keys($rows($this)), RESOURCE_LOCK_NOT_AVAILABLE));
})->with([
    'criação pela recepção' => [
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
        fn (TestCase $test): array => [
            'sala' => ['rooms', $test->room->id],
            'equipamento' => ['equipment', $test->equipment->id],
        ],
        201,
    ],
    'edição que troca de sala' => [
        function (TestCase $test): TestResponse {
            $test->booked ??= resourceLockBookedAppointment($test, $test->otherRoom);

            Passport::actingAs($test->receptionist);

            return $test->putJson("/api/v1/appointments/{$test->booked->id}", [
                'professional_id' => $test->professional->id,
                'procedure_id' => $test->procedure->id,
                'room_id' => $test->room->id,
                'starts_at' => '2026-09-10T10:00:00',
            ]);
        },
        fn (TestCase $test): array => [
            'sala nova' => ['rooms', $test->room->id],
            'sala de origem' => ['rooms', $test->otherRoom->id],
            'equipamento' => ['equipment', $test->equipment->id],
        ],
        200,
    ],
]);

it('mantém travado o recurso da manutenção enquanto grava a janela e marca os agendamentos', function (string $resource, bool $existing): void {
    $type = $resource === 'room' ? Room::class : Equipment::class;
    $id = $resource === 'room' ? $this->room->id : $this->equipment->id;
    $table = $resource === 'room' ? 'rooms' : 'equipment';

    $window = $existing ? resourceLockWindow($this, $type, $id) : null;

    $outcome = new stdClass;
    $outcome->rivalErrors = null;

    rivalLocksWhileWritingMaintenance($outcome, fn (): array => ['recurso' => [$table, $id]]);

    Passport::actingAs($this->admin);

    $payload = ['starts_at' => '2026-09-13 08:00:00', 'ends_at' => '2026-09-13 18:00:00'];

    $response = $window === null
        ? $this->postJson('/api/v1/maintenance-windows', [...$payload, 'maintainable_type' => $resource, 'maintainable_id' => $id])
        : $this->putJson("/api/v1/maintenance-windows/{$window->id}", $payload);

    $response->assertSuccessful();

    expect($outcome->rivalErrors)->toBe(['recurso' => RESOURCE_LOCK_NOT_AVAILABLE]);
})->with([
    'sala agendada' => ['room', false],
    'equipamento agendado' => ['equipment', false],
    'sala reagendada' => ['room', true],
    'equipamento reagendado' => ['equipment', true],
]);

it('trava profissional, salas e equipamentos em ordem de id sempre nessa sequência, para dois agendamentos não se travarem em cruz', function (): void {
    [$lower, $higher] = collect([$this->room, $this->otherRoom])->sortBy('id')->values()->all();

    EquipmentReservations::require($this->procedure, Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'room_id' => null]));

    $booked = resourceLockBookedAppointment($this, $lower);

    $locks = [];

    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        if (str_ends_with($query->sql, 'for update') && preg_match('/from "(users|rooms|equipment)"/', $query->sql, $table)) {
            $locks[] = ['table' => $table[1], 'sql' => $query->sql];
        }
    });

    Passport::actingAs($this->receptionist);

    $this->putJson("/api/v1/appointments/{$booked->id}", [
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->procedure->id,
        'room_id' => $higher->id,
        'starts_at' => '2026-09-10T10:00:00',
    ])->assertOk();

    expect(array_column($locks, 'table'))->toBe(['users', 'rooms', 'equipment'])
        ->and($locks[1]['sql'])->toContain('order by "id" asc')
        ->and($locks[2]['sql'])->toContain('order by "id" asc');
});

it('trava a sala atual e a nova do equipamento antes de gravar a troca de sala', function (): void {
    $this->equipment->update(['room_id' => $this->room->id]);

    $outcome = new stdClass;
    $outcome->rivalErrors = null;

    rivalLocksWhileWritingEquipment($outcome, fn (): array => [
        'sala atual' => ['rooms', $this->room->id],
        'sala nova' => ['rooms', $this->otherRoom->id],
    ]);

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/equipment/{$this->equipment->id}", [
        'name' => $this->equipment->name,
        'room_id' => $this->otherRoom->id,
    ])->assertOk();

    expect($outcome->rivalErrors)->toBe([
        'sala atual' => RESOURCE_LOCK_NOT_AVAILABLE,
        'sala nova' => RESOURCE_LOCK_NOT_AVAILABLE,
    ])->and($this->equipment->fresh()->room_id)->toBe($this->otherRoom->id);
});

it('trava a sala em que o equipamento está no momento da troca, e não a lida antes, quando outra troca o move no meio do caminho', function (): void {
    $this->equipment->update(['room_id' => $this->room->id]);
    $targetRoom = Room::factory()->create(['clinic_id' => $this->clinic->id]);

    $outcome = new stdClass;
    $outcome->moved = false;
    $outcome->rivalErrors = null;

    rivalMovesEquipmentAfterFirstRead(
        $outcome,
        fn () => DB::connection('concurrent')->table('equipment')->where('id', $this->equipment->id)->update(['room_id' => $this->otherRoom->id]),
        fn (): array => [
            'sala lida antes' => ['rooms', $this->room->id],
            'sala atual' => ['rooms', $this->otherRoom->id],
            'sala nova' => ['rooms', $targetRoom->id],
        ],
    );

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/equipment/{$this->equipment->id}", [
        'name' => $this->equipment->name,
        'room_id' => $targetRoom->id,
    ])->assertOk();

    expect($outcome->rivalErrors)->toBe([
        'sala lida antes' => null,
        'sala atual' => RESOURCE_LOCK_NOT_AVAILABLE,
        'sala nova' => RESOURCE_LOCK_NOT_AVAILABLE,
    ])->and($this->equipment->fresh()->room_id)->toBe($targetRoom->id);
});

it('trava a sala excluída em que o equipamento ainda está antes de gravar a troca de sala', function (): void {
    $this->equipment->update(['room_id' => $this->room->id]);
    $this->room->delete();

    $outcome = new stdClass;
    $outcome->rivalErrors = null;

    rivalLocksWhileWritingEquipment($outcome, fn (): array => [
        'sala excluída' => ['rooms', $this->room->id],
    ]);

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/equipment/{$this->equipment->id}", [
        'name' => $this->equipment->name,
        'room_id' => $this->otherRoom->id,
    ])->assertOk();

    expect($outcome->rivalErrors)->toBe(['sala excluída' => RESOURCE_LOCK_NOT_AVAILABLE]);
});

it('responde 404 no formato padrão quando o equipamento é excluído entre a leitura e a trava da sala', function (): void {
    $this->equipment->update(['room_id' => $this->room->id]);

    $outcome = new stdClass;
    $outcome->moved = false;
    $outcome->rivalErrors = null;

    rivalMovesEquipmentAfterFirstRead(
        $outcome,
        fn () => DB::connection('concurrent')->table('equipment')->where('id', $this->equipment->id)->update(['deleted_at' => now()]),
        fn (): array => [],
    );

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/equipment/{$this->equipment->id}", [
        'name' => 'Nome novo',
        'room_id' => $this->otherRoom->id,
    ])->assertNotFound()->assertJson(['error' => true, 'code' => 'NOT_FOUND']);

    expect(DB::table('equipment')->where('id', $this->equipment->id)->value('room_id'))->toBe($this->room->id)
        ->and(DB::transactionLevel())->toBe(0);
});

it('não deixa transação aberta quando a troca de sala do equipamento esbarra em sala travada', function (): void {
    $this->equipment->update(['room_id' => $this->room->id]);

    $levelBefore = DB::connection('concurrent')->transactionLevel();
    $rivalError = null;

    DB::transaction(function () use (&$rivalError): void {
        DB::table('rooms')->where('id', $this->otherRoom->id)->lockForUpdate()->first();

        $rivalError = rivalMovesEquipment($this->admin, $this->equipment, $this->otherRoom);
    });

    $levelAfter = DB::connection('concurrent')->transactionLevel();

    expect($rivalError)->toBe(RESOURCE_LOCK_NOT_AVAILABLE)
        ->and($levelAfter)->toBe($levelBefore)
        ->and($this->equipment->fresh()->room_id)->toBe($this->room->id);
});

it('recusa a troca de sala do equipamento enquanto um agendamento confere a compatibilidade com a sala atual, sem gravar agendamento incompatível', function (): void {
    $this->equipment->update(['room_id' => $this->room->id]);

    $outcome = new stdClass;
    $outcome->moved = false;
    $outcome->rivalError = null;

    rivalMovesEquipmentWhileCheckingAbsence($outcome, fn (): ?string => rivalMovesEquipment($this->admin, $this->equipment, $this->otherRoom));

    Passport::actingAs($this->receptionist);

    $response = $this->postJson('/api/v1/appointments', [
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->procedure->id,
        'room_id' => $this->room->id,
        'starts_at' => '2026-09-10T10:00:00',
    ])->assertCreated();

    expect($outcome->rivalError)->toBe(RESOURCE_LOCK_NOT_AVAILABLE)
        ->and(Appointment::findOrFail($response->json('data.id'))->room_id)->toBe($this->equipment->fresh()->room_id);
});

it('grava os vínculos de profissionais do procedimento antes dos de equipamentos', function (Closure $send): void {
    $inserts = [];

    DB::listen(function (QueryExecuted $query) use (&$inserts): void {
        if (preg_match('/^insert into "(procedure_professional|procedure_equipment)"/', $query->sql, $table)) {
            $inserts[] = $table[1];
        }
    });

    Passport::actingAs($this->admin);

    $send($this, procedurePayload([
        'equipment_ids' => [$this->equipment->id],
        'professional_ids' => [$this->professional->id],
    ]))->assertSuccessful();

    expect($inserts)->toBe(['procedure_professional', 'procedure_equipment']);
})->with([
    'criação' => [fn (TestCase $test, array $payload): TestResponse => $test->postJson('/api/v1/procedures', $payload)],
    'edição' => [function (TestCase $test, array $payload): TestResponse {
        $procedure = Procedure::factory()->create(['clinic_id' => $test->clinic->id]);

        return $test->putJson("/api/v1/procedures/{$procedure->id}", $payload);
    }],
]);
