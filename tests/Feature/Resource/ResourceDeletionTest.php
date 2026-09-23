<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Commission;
use App\Models\Equipment;
use App\Models\Procedure;
use App\Models\Room;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

function deletionMember(string $clinicId, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    $user = User::factory()->create(['clinic_id' => $clinicId, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

function createdResourceIn(string $segment, string $clinicId, string $name): Model
{
    return match ($segment) {
        'procedures' => Procedure::factory()->create(['clinic_id' => $clinicId, 'name' => $name]),
        'equipment' => Equipment::factory()->create(['clinic_id' => $clinicId, 'name' => $name]),
        'rooms' => Room::factory()->create(['clinic_id' => $clinicId, 'name' => $name]),
    };
}

function creationPayloadFor(string $segment, string $name): array
{
    return match ($segment) {
        'procedures' => [
            'name' => $name,
            'duration_minutes' => 60,
            'price' => 250.00,
            'commission_type' => 'percentage',
            'commission_value' => 10,
        ],
        'equipment' => ['name' => $name, 'model' => 'Model-N', 'serial_number' => null, 'room_id' => null],
        'rooms' => ['name' => $name, 'capacity' => 3],
    };
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    $this->admin = deletionMember($this->clinic->id, 'admin');
    $this->professional = deletionMember($this->clinic->id, 'professional');
    $this->client = deletionMember($this->clinic->id, 'client');
});

it('preserva o histórico do procedimento excluído na agenda, no histórico do cliente e na comissão', function (): void {
    $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Botox Descontinuado']);

    $startsAt = CarbonImmutable::parse('2026-03-10 09:00:00');

    $appointment = Appointment::factory()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $procedure->id,
        'status' => AppointmentStatus::Completed,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addHour(),
    ]);

    $commission = Commission::factory()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $appointment->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $procedure->id,
    ]);

    Passport::actingAs($this->admin);

    $this->deleteJson("/api/v1/procedures/{$procedure->id}")->assertNoContent();

    $agenda = $this->getJson('/api/v1/appointments?date='.$startsAt->format('Y-m-d'))->assertOk();

    expect(collect($agenda->json('data'))->firstWhere('id', $appointment->id))
        ->not->toBeNull()
        ->and(collect($agenda->json('data'))->firstWhere('id', $appointment->id)['procedure']['name'])
        ->toBe('Botox Descontinuado');

    $this->getJson("/api/v1/clients/{$this->client->id}/appointments")
        ->assertOk()
        ->assertJsonPath('data.0.id', $appointment->id)
        ->assertJsonPath('data.0.procedure.name', 'Botox Descontinuado');

    $this->assertDatabaseHas('commissions', ['id' => $commission->id, 'procedure_id' => $procedure->id]);
    $this->assertDatabaseHas('appointments', ['id' => $appointment->id, 'procedure_id' => $procedure->id, 'deleted_at' => null]);
});

it('libera o nome do recurso excluído para um novo cadastro', function (string $segment): void {
    $original = createdResourceIn($segment, $this->clinic->id, 'Nome Reaproveitado');

    Passport::actingAs($this->admin);

    $this->deleteJson("/api/v1/{$segment}/{$original->id}")->assertNoContent();

    $novo = $this->postJson("/api/v1/{$segment}", creationPayloadFor($segment, 'Nome Reaproveitado'))
        ->assertCreated()
        ->assertJsonPath('data.name', 'Nome Reaproveitado');

    expect($novo->json('data.id'))->not->toBe($original->id);
})->with([
    'procedimento' => 'procedures',
    'equipamento' => 'equipment',
    'sala' => 'rooms',
]);

it('aceita o mesmo nome de novo com várias exclusões homônimas acumuladas', function (string $segment): void {
    Passport::actingAs($this->admin);

    $excluidos = [];

    foreach (range(1, 2) as $rodada) {
        $id = $this->postJson("/api/v1/{$segment}", creationPayloadFor($segment, 'Nome Reciclado'))
            ->assertCreated()
            ->json('data.id');

        $this->deleteJson("/api/v1/{$segment}/{$id}")->assertNoContent();

        $excluidos[] = $id;
    }

    $this->postJson("/api/v1/{$segment}", creationPayloadFor($segment, 'Nome Reciclado'))
        ->assertCreated()
        ->assertJsonPath('data.name', 'Nome Reciclado');

    foreach ($excluidos as $id) {
        $this->assertSoftDeleted($segment, ['id' => $id, 'name' => 'Nome Reciclado']);
    }
})->with([
    'equipamento' => 'equipment',
    'sala' => 'rooms',
]);
