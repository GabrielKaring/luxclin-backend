<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Repositories\Eloquent\AppointmentRepository;
use App\Repositories\Eloquent\UserRepository;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Tests\Support\PortalFixtures;
use Tests\TestCase;

uses(DatabaseTruncation::class);

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('As constraints de sobreposição existem apenas no PostgreSQL.');
    }

    config(['database.connections.concurrent' => config('database.connections.pgsql')]);

    Carbon::setTestNow('2026-09-09 12:00:00');

    PortalFixtures::boot($this);

    $this->slotStart = Carbon::now()->addDays(2)->setTime(14, 0);
});

afterEach(function (): void {
    if (DB::getDriverName() === 'pgsql') {
        $this->truncateTablesForAllConnections();
    }
});

function commitRivalPortalAppointment(): void
{
    /** @var TestCase $test */
    $test = test();

    $rival = DB::connection('concurrent');
    $rival->statement("SET lock_timeout = '2s'");

    $rival->table('appointments')->insert([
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

function racePortalInsert(): void
{
    app()->bind(UserRepositoryInterface::class, fn () => new class extends UserRepository
    {
        public function lockForUpdate(string $id): void {}
    });

    app()->bind(AppointmentRepositoryInterface::class, fn () => new class extends AppointmentRepository
    {
        public function create(array $data, array $equipmentIds = []): Appointment
        {
            commitRivalPortalAppointment();

            return parent::create($data, $equipmentIds);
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
