<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\User;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use App\Repositories\Eloquent\AppointmentRepository;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/*
 * Como no agendamento da recepção, a corrida só é observável com dados
 * commitados e uma segunda conexão real — o que a transação do RefreshDatabase
 * impediria.
 */
uses(DatabaseTruncation::class);

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('As constraints de sobreposição existem apenas no PostgreSQL.');
    }

    config(['database.connections.concurrent' => config('database.connections.pgsql')]);

    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->client = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->client->assignRole('client');

    $this->professional = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->professional->assignRole('professional');

    $this->procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'duration_minutes' => 60,
        'equipment_id' => null,
        'available_online' => true,
    ]);

    // 14:00 UTC = 11:00 em São Paulo: dentro do expediente da clínica, para que
    // o que barra a segunda reserva seja a corrida, não a janela de funcionamento.
    $this->slotStart = Carbon::now()->addDays(2)->setTime(14, 0);
});

/*
 * Sem transação envolvendo o teste, os dados criados aqui ficam commitados e
 * sobrevivem ao arquivo — outros arquivos, que usam RefreshDatabase, herdariam
 * essas linhas e falhariam de forma intermitente (e-mail duplicado, por
 * exemplo). Limpa o rastro ao fim de cada cenário.
 */
afterEach(function (): void {
    if (DB::getDriverName() === 'pgsql') {
        $this->truncateTablesForAllConnections();
    }
});

/**
 * Ocupa o horário do profissional por fora da conexão da requisição,
 * commitando na hora — o agendamento rival que venceu a corrida.
 */
function commitRivalPortalAppointment(): void
{
    /** @var TestCase $test */
    $test = test();

    DB::connection('concurrent')->table('appointments')->insert([
        'id' => (string) Str::uuid(),
        'clinic_id' => $test->clinic->id,
        'client_id' => $test->client->id,
        'professional_id' => $test->professional->id,
        'procedure_id' => $test->procedure->id,
        'room_id' => null,
        'equipment_id' => null,
        'starts_at' => $test->slotStart,
        'ends_at' => $test->slotStart->copy()->addMinutes(60),
        'status' => AppointmentStatus::Pending,
        'price' => 100,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/**
 * Faz a rival commitar entre a verificação de disponibilidade e a inserção —
 * a janela em que a pré-checagem já passou e só a constraint do banco barra.
 */
function racePortalInsert(): void
{
    app()->bind(AppointmentRepositoryInterface::class, fn () => new class extends AppointmentRepository
    {
        public function create(array $data): Appointment
        {
            commitRivalPortalAppointment();

            return parent::create($data);
        }
    });
}

function postPortalAppointment(): TestResponse
{
    /** @var TestCase $test */
    $test = test();

    Passport::actingAs($test->client);

    return $test->postJson('/api/v1/portal/appointments', [
        'professional_id' => $test->professional->id,
        'procedure_id' => $test->procedure->id,
        'starts_at' => $test->slotStart->toIso8601String(),
    ]);
}

it('devolve 422 no portal quando o horário é tomado durante a criação', function (): void {
    racePortalInsert();

    postPortalAppointment()
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('starts_at', 'details');

    expect(Appointment::withoutGlobalScopes()->count())->toBe(1);
});

it('reporta o conflito da corrida no portal com a mesma mensagem da pré-checagem', function (): void {
    racePortalInsert();

    postPortalAppointment()
        ->assertUnprocessable()
        ->assertJsonPath(
            'details.starts_at.0',
            'O profissional já possui um agendamento nesse horário.'
        );
});
