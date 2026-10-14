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
use App\Repositories\Contracts\EquipmentRepositoryInterface;
use App\Repositories\Contracts\RoomRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Repositories\Eloquent\AppointmentRepository;
use App\Repositories\Eloquent\EquipmentRepository;
use App\Repositories\Eloquent\RoomRepository;
use App\Repositories\Eloquent\UserRepository;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

uses(DatabaseTruncation::class);

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('As constraints de sobreposição existem apenas no PostgreSQL.');
    }

    config(['database.connections.concurrent' => config('database.connections.pgsql')]);

    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->receptionist = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->receptionist->assignRole('receptionist');

    $this->client = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->professional = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->professional->assignRole('professional');

    $this->room = Room::factory()->create(['clinic_id' => $this->clinic->id]);

    $this->procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'duration_minutes' => 60,
    ]);

    // Pré-condição do POST /appointments: profissional habilitado ao procedimento.
    $this->procedure->professionals()->attach($this->professional->id);

    // 13:00 UTC = 10:00 no fuso local da clínica (America/Sao_Paulo, -03:00),
    // dentro da janela de funcionamento (08:00–18:00 local) para que as
    // sugestões do 409 caiam na grade da clínica.
    $this->slotStart = Carbon::now()->addDays(2)->setTime(13, 0);
});

afterEach(function (): void {
    if (DB::getDriverName() === 'pgsql') {
        $this->truncateTablesForAllConnections();
    }
});

/**
 * Insere um agendamento por fora da conexão da requisição, commitando na hora —
 * a requisição rival que venceu a corrida.
 */
function commitRivalAppointment(array $overrides = [], array $equipmentIds = []): void
{
    /** @var TestCase $test */
    $test = test();

    $rival = DB::connection('concurrent');
    $rival->statement("SET lock_timeout = '2s'");

    $appointment = array_merge([
        'id' => (string) Str::uuid(),
        'clinic_id' => $test->clinic->id,
        'client_id' => $test->client->id,
        'professional_id' => $test->professional->id,
        'procedure_id' => $test->procedure->id,
        'room_id' => $test->room->id,
        'starts_at' => $test->slotStart,
        'ends_at' => $test->slotStart->copy()->addMinutes(60),
        'status' => AppointmentStatus::Pending,
        'price' => 100,
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides);

    $rival->transaction(function () use ($rival, $appointment, $equipmentIds): void {
        $rival->table('appointments')->insert($appointment);

        foreach ($equipmentIds as $equipmentId) {
            $rival->table('appointment_equipment')->insert([
                'appointment_id' => $appointment['id'],
                'equipment_id' => $equipmentId,
                'starts_at' => $appointment['starts_at'],
                'ends_at' => $appointment['ends_at'],
                'occupies_agenda' => $appointment['status']->occupiesAgenda(),
            ]);
        }
    });
}

/**
 * Faz a rival commitar entre a verificação de disponibilidade e a inserção —
 * a janela exata em que o FOR UPDATE não protege, por não existir linha para
 * travar enquanto o horário está livre.
 */
function raceOnInsert(array $rivalOverrides = [], array $rivalEquipmentIds = []): void
{
    app()->bind(AppointmentRepositoryInterface::class, fn () => new class($rivalOverrides, $rivalEquipmentIds) extends AppointmentRepository
    {
        public function __construct(private readonly array $rivalOverrides, private readonly array $rivalEquipmentIds) {}

        public function create(array $data, array $equipmentIds = []): Appointment
        {
            commitRivalAppointment($this->rivalOverrides, $this->rivalEquipmentIds);

            return parent::create($data, $equipmentIds);
        }
    });
}

function bypassReceptionResourceLocks(): void
{
    app()->bind(UserRepositoryInterface::class, fn () => new class extends UserRepository
    {
        /**
         * Não trava: simula um gravador que escapa da trava do profissional,
         * o único jeito de a rival gravar o mesmo profissional no meio da
         * requisição e chegar à constraint de sobreposição do banco.
         */
        public function lockForUpdate(string $id): void {}
    });

    app()->bind(RoomRepositoryInterface::class, fn () => new class extends RoomRepository
    {
        /**
         * Não trava: com a sala travada, a chave estrangeira da rival esperaria
         * o fim da requisição em vez de chegar à constraint de sobreposição.
         */
        public function lockForUpdate(array $ids): void {}
    });

    app()->bind(EquipmentRepositoryInterface::class, fn () => new class extends EquipmentRepository
    {
        /**
         * Não trava: com o equipamento travado, a chave estrangeira da rival
         * esperaria o fim da requisição em vez de chegar à constraint.
         */
        public function lockForUpdate(array $ids): void {}
    });
}

function postAppointment(): TestResponse
{
    /** @var TestCase $test */
    $test = test();

    Passport::actingAs($test->receptionist);

    return $test->postJson('/api/v1/appointments', [
        'client_id' => $test->client->id,
        'professional_id' => $test->professional->id,
        'procedure_id' => $test->procedure->id,
        'room_id' => $test->room->id,
        'starts_at' => $test->slotStart->toIso8601String(),
    ]);
}

it('aceita apenas uma de duas criações concorrentes no mesmo horário', function (): void {
    bypassReceptionResourceLocks();
    raceOnInsert();

    $response = postAppointment()
        ->assertStatus(409)
        ->assertJsonPath('code', 'RESOURCE_CONFLICT')
        ->assertJsonPath('conflict', 'professional')
        ->assertJsonPath('resource.id', $this->professional->id)
        ->assertJsonPath('resource.starts_at', $this->slotStart->toISOString())
        ->assertJsonPath('message', "{$this->professional->name} já tem um agendamento das 10:00 às 11:00.");

    // O conflito vindo da constraint do banco também traz as sugestões, e elas
    // saem em UTC (11:00 local = próximo slot livre após o
    // horário ocupado das 10:00–11:00 local).
    expect($response->json('suggestions'))->toContain(
        $this->slotStart->copy()->setTimezone('America/Sao_Paulo')->setTime(11, 0)->toISOString()
    );

    expect(Appointment::withoutGlobalScopes()->count())->toBe(1);
});

it('identifica a sala como recurso conflitante quando só ela colide', function (): void {
    $otherProfessional = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $otherProfessional->assignRole('professional');

    bypassReceptionResourceLocks();
    raceOnInsert(['professional_id' => $otherProfessional->id]);

    postAppointment()
        ->assertStatus(409)
        ->assertJsonPath('conflict', 'room')
        ->assertJsonPath('resource.id', $this->room->id);

    expect(Appointment::withoutGlobalScopes()->count())->toBe(1);
});

it('identifica o equipamento como recurso conflitante quando a rival reserva só um dos equipamentos do procedimento', function (): void {
    [$laser, $cooler] = Equipment::factory()->count(2)->create(['clinic_id' => $this->clinic->id]);

    $this->procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'duration_minutes' => 60,
    ]);
    $this->procedure->equipment()->attach([$laser->id, $cooler->id]);
    $this->procedure->professionals()->attach($this->professional->id);

    $otherProfessional = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);

    $otherProfessional->assignRole('professional');
    $otherRoom = Room::factory()->create(['clinic_id' => $this->clinic->id]);

    bypassReceptionResourceLocks();
    raceOnInsert([
        'professional_id' => $otherProfessional->id,
        'room_id' => $otherRoom->id,
    ], [$cooler->id]);

    postAppointment()
        ->assertStatus(409)
        ->assertJsonPath('conflict', 'equipment')
        ->assertJsonPath('resource.id', $cooler->id);

    expect(Appointment::withoutGlobalScopes()->count())->toBe(1);
});

it('mantém o conflito genérico, sem resource, quando a reserva que venceu a disputa some antes de ser relida', function (): void {
    bypassReceptionResourceLocks();

    app()->bind(AppointmentRepositoryInterface::class, fn () => new class extends AppointmentRepository
    {
        public function create(array $data, array $equipmentIds = []): Appointment
        {
            $rivalId = (string) Str::uuid();
            commitRivalAppointment(['id' => $rivalId]);

            try {
                return parent::create($data, $equipmentIds);
            } finally {
                DB::connection('concurrent')->table('appointments')->where('id', $rivalId)->delete();
            }
        }
    });

    $response = postAppointment()
        ->assertStatus(409)
        ->assertJsonPath('conflict', 'professional')
        ->assertJsonPath('message', 'O profissional já possui um agendamento nesse horário.')
        ->assertJsonMissingPath('resource');

    expect($response->json('suggestions'))->not->toBeEmpty()
        ->and(Appointment::withoutGlobalScopes()->count())->toBe(0);
});

it('não impede que um horário liberado por cancelamento seja reocupado', function (): void {
    commitRivalAppointment(['status' => AppointmentStatus::Cancelled]);

    postAppointment()->assertStatus(201);
});
