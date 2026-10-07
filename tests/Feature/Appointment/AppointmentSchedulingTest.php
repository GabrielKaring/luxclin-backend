<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\ClinicalRecord;
use App\Models\Equipment;
use App\Models\Procedure;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\EquipmentReservations;
use Tests\TestCase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->receptionist = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->receptionist->assignRole('receptionist');

    $this->client = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->professional = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->professional->assignRole('professional');

    $this->room = Room::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->equipment = Equipment::factory()->create(['clinic_id' => $this->clinic->id]);

    $this->procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'duration_minutes' => 60,
        'equipment_id' => null,
    ]);

    // O agendamento só aceita profissional habilitado ao procedimento; sem o
    // vínculo o POST para em 422 antes de qualquer checagem de conflito.
    enableProfessionals($this->procedure, $this->professional);

    // 13:00 UTC = 10:00 no fuso local da clínica (America/Sao_Paulo, -03:00).
    // Os agendamentos são armazenados/consultados em UTC, então mantemos a base
    // em UTC (wall == instante); 10:00 local fica dentro da janela 08:00–18:00.
    $this->slotStart = Carbon::now()->addDays(2)->setTime(13, 0);
});

/**
 * Habilita os profissionais informados a executar o procedimento
 * (`procedure_professional`), pré-condição do POST /appointments.
 */
function enableProfessionals(Procedure $procedure, User ...$professionals): Procedure
{
    $procedure->professionals()->syncWithoutDetaching(
        collect($professionals)->pluck('id')->all()
    );

    return $procedure;
}

function bookExisting(array $overrides = []): Appointment
{
    /** @var TestCase $test */
    $test = test();

    return Appointment::factory()->create(array_merge([
        'clinic_id' => $test->clinic->id,
        'client_id' => $test->client->id,
        'professional_id' => $test->professional->id,
        'procedure_id' => $test->procedure->id,
        'room_id' => $test->room->id,
        'starts_at' => $test->slotStart,
        'ends_at' => $test->slotStart->copy()->addMinutes(60),
        'status' => AppointmentStatus::Pending,
    ], $overrides));
}

/**
 * Horário de início de um slot dado no relógio local da clínica
 * (America/Sao_Paulo) e devolvido em UTC com Z, que é o formato em que o endpoint
 * de disponibilidade e as sugestões do 409 devolvem os horários. `$this->slotStart`
 * é UTC 13:00, ou seja 10:00 local, então `localSlot(8)` resulta em `...T11:00:00.000000Z`.
 */
function localSlot(int $hour, int $minute = 0): string
{
    return test()->slotStart->copy()
        ->setTimezone('America/Sao_Paulo')
        ->setTime($hour, $minute)
        ->toISOString();
}

// ─── GET /api/v1/appointments ────────────────────────────────────────────────

it('lista os agendamentos do dia com as relações carregadas', function (): void {
    bookExisting();

    Passport::actingAs($this->receptionist);

    $this->getJson('/api/v1/appointments?date='.$this->slotStart->format('Y-m-d'))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonStructure(['data' => [['id', 'starts_at', 'professional', 'procedure', 'room']]]);
});

it('filtra a agenda por profissional', function (): void {
    $otherProfessional = User::factory()->create(['clinic_id' => $this->clinic->id]);
    $otherProfessional->assignRole('professional');
    bookExisting();
    bookExisting(['professional_id' => $otherProfessional->id, 'starts_at' => $this->slotStart->copy()->addHours(3), 'ends_at' => $this->slotStart->copy()->addHours(4)]);

    Passport::actingAs($this->receptionist);

    $this->getJson('/api/v1/appointments?'.http_build_query([
        'date' => $this->slotStart->format('Y-m-d'),
        'professional_id' => $otherProfessional->id,
    ]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.professional_id', $otherProfessional->id);
});

it('retorna 403 ao listar a agenda com papel client', function (): void {
    $this->client->assignRole('client');
    Passport::actingAs($this->client);

    $this->getJson('/api/v1/appointments?date='.$this->slotStart->format('Y-m-d'))
        ->assertForbidden();
});

// ─── POST /api/v1/appointments ───────────────────────────────────────────────

it('cria agendamento com sucesso e calcula o término pela duração', function (): void {
    Passport::actingAs($this->receptionist);

    $this->postJson('/api/v1/appointments', [
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->procedure->id,
        'room_id' => $this->room->id,
        'starts_at' => $this->slotStart->toIso8601String(),
    ])
        ->assertCreated()
        ->assertJsonStructure(['data' => ['id', 'status', 'starts_at', 'ends_at', 'room_id', 'professional', 'procedure']])
        ->assertJsonPath('data.status', 'pending');

    $this->assertDatabaseHas('appointments', [
        'client_id' => $this->client->id,
        'room_id' => $this->room->id,
        'ends_at' => $this->slotStart->copy()->addMinutes(60)->format('Y-m-d H:i:s'),
    ]);
});

it('retorna 409 conflict=professional quando o profissional já está ocupado', function (): void {
    $otherRoom = Room::factory()->create(['clinic_id' => $this->clinic->id]);
    bookExisting();

    Passport::actingAs($this->receptionist);

    $this->postJson('/api/v1/appointments', [
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->procedure->id,
        'room_id' => $otherRoom->id,
        'starts_at' => $this->slotStart->copy()->addMinutes(30)->toIso8601String(),
    ])
        ->assertStatus(409)
        ->assertJsonPath('conflict', 'professional');
});

it('não conflita com agendamento que liberou o horário', function (AppointmentStatus $status): void {
    bookExisting(['status' => $status]);

    Passport::actingAs($this->receptionist);

    $this->postJson('/api/v1/appointments', [
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->procedure->id,
        'room_id' => $this->room->id,
        'starts_at' => $this->slotStart->toIso8601String(),
    ])->assertCreated();
})->with([
    'cancelado' => AppointmentStatus::Cancelled,
    'falta' => AppointmentStatus::NoShow,
]);

it('retorna 409 conflict=room quando a sala já está ocupada', function (): void {
    $otherProfessional = User::factory()->create(['clinic_id' => $this->clinic->id]);
    $otherProfessional->assignRole('professional');
    enableProfessionals($this->procedure, $otherProfessional);
    bookExisting();

    Passport::actingAs($this->receptionist);

    $this->postJson('/api/v1/appointments', [
        'client_id' => $this->client->id,
        'professional_id' => $otherProfessional->id,
        'procedure_id' => $this->procedure->id,
        'room_id' => $this->room->id,
        'starts_at' => $this->slotStart->copy()->addMinutes(30)->toIso8601String(),
    ])
        ->assertStatus(409)
        ->assertJsonPath('conflict', 'room');
});

it('retorna 409 conflict=equipment quando o equipamento do procedimento está em uso', function (): void {
    $procedureWithEquipment = enableProfessionals(EquipmentReservations::require(Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'duration_minutes' => 60,
    ]), $this->equipment), $this->professional);
    $otherProfessional = User::factory()->create(['clinic_id' => $this->clinic->id]);
    $otherProfessional->assignRole('professional');
    $otherRoom = Room::factory()->create(['clinic_id' => $this->clinic->id]);

    // Ocupa o equipamento com outro profissional e outra sala no mesmo horário.
    EquipmentReservations::reserve(bookExisting([
        'professional_id' => $otherProfessional->id,
        'room_id' => $otherRoom->id,
        'procedure_id' => $procedureWithEquipment->id,
    ]), $this->equipment);

    Passport::actingAs($this->receptionist);

    $this->postJson('/api/v1/appointments', [
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $procedureWithEquipment->id,
        'room_id' => $this->room->id,
        'starts_at' => $this->slotStart->copy()->addMinutes(30)->toIso8601String(),
    ])
        ->assertStatus(409)
        ->assertJsonPath('conflict', 'equipment');
});

// ─── Sugestões de horário no corpo do 409 ────────────────────────────────────

it('sugere os 3 próximos horários livres a partir do horário solicitado no 409', function (): void {
    $otherRoom = Room::factory()->create(['clinic_id' => $this->clinic->id]);
    // Profissional e sala ocupados das 10h às 11h.
    bookExisting();

    Passport::actingAs($this->receptionist);

    $response = $this->postJson('/api/v1/appointments', [
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->procedure->id,
        'room_id' => $otherRoom->id,
        'starts_at' => $this->slotStart->copy()->addMinutes(30)->toIso8601String(),
    ])
        ->assertStatus(409)
        ->assertJsonPath('conflict', 'professional');

    $suggestions = $response->json('suggestions');

    // Ocupado 10:00–11:00 local; próximos livres saem no fuso local da clínica.
    expect($suggestions)->toHaveCount(3)
        ->and($suggestions[0])->toBe(localSlot(11, 0))
        ->and($suggestions[1])->toBe(localSlot(11, 30))
        ->and($suggestions[2])->toBe(localSlot(12, 0));
});

it('sugere apenas horários que respeitam os três recursos', function (): void {
    $procedureWithEquipment = enableProfessionals(EquipmentReservations::require(Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'duration_minutes' => 60,
    ]), $this->equipment), $this->professional);
    $otherProfessional = User::factory()->create(['clinic_id' => $this->clinic->id]);
    $otherProfessional->assignRole('professional');
    $otherRoom = Room::factory()->create(['clinic_id' => $this->clinic->id]);

    // Profissional pedido livre, mas o equipamento fica ocupado das 11h às 12h;
    // o slot das 11h não pode ser sugerido.
    bookExisting();
    // Equipamento ocupado 11:00–12:00 local (UTC 14:00–15:00, base +3h).
    EquipmentReservations::reserve(bookExisting([
        'professional_id' => $otherProfessional->id,
        'room_id' => $otherRoom->id,
        'procedure_id' => $procedureWithEquipment->id,
        'starts_at' => $this->slotStart->copy()->setTime(14, 0),
        'ends_at' => $this->slotStart->copy()->setTime(15, 0),
    ]), $this->equipment);

    Passport::actingAs($this->receptionist);

    $response = $this->postJson('/api/v1/appointments', [
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $procedureWithEquipment->id,
        'room_id' => $otherRoom->id,
        'starts_at' => $this->slotStart->copy()->addMinutes(30)->toIso8601String(),
    ])
        ->assertStatus(409);

    $suggestions = $response->json('suggestions');
    $blocked = localSlot(11, 0);

    expect($suggestions)->not->toContain($blocked)
        ->and($suggestions[0])->toBe(localSlot(12, 0));
});

it('no conflito de sala não sugere o horário solicitado e restringe à sala escolhida', function (): void {
    $otherProfessional = User::factory()->create(['clinic_id' => $this->clinic->id]);
    $otherProfessional->assignRole('professional');
    // A sala escolhida fica ocupada das 10h às 11h por outro profissional;
    // o profissional solicitado está livre — conflito é só de sala.
    bookExisting([
        'professional_id' => $otherProfessional->id,
        'starts_at' => $this->slotStart,
        'ends_at' => $this->slotStart->copy()->addMinutes(60),
    ]);

    Passport::actingAs($this->receptionist);

    $response = $this->postJson('/api/v1/appointments', [
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->procedure->id,
        'room_id' => $this->room->id,
        'starts_at' => $this->slotStart->toIso8601String(),
    ])
        ->assertStatus(409)
        ->assertJsonPath('conflict', 'room');

    $suggestions = $response->json('suggestions');
    // O horário solicitado (10:00 local) não pode aparecer entre as sugestões.
    $requested = localSlot(10, 0);

    expect($suggestions)->not->toContain($requested)
        ->and($suggestions[0])->toBe(localSlot(11, 0));
});

it('retorna sugestões vazias quando o dia não tem mais horário livre', function (): void {
    // 17:00 local (UTC 20:00) é o último slot possível da janela (fecha 18:00,
    // procedimento de 60 min). Ocupado pelo próprio profissional, não sobra vaga.
    $lateStart = $this->slotStart->copy()->setTime(20, 0);
    bookExisting([
        'starts_at' => $lateStart,
        'ends_at' => $lateStart->copy()->addMinutes(60),
    ]);

    Passport::actingAs($this->receptionist);

    $response = $this->postJson('/api/v1/appointments', [
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->procedure->id,
        'room_id' => $this->room->id,
        'starts_at' => $lateStart->toIso8601String(),
    ])
        ->assertStatus(409)
        ->assertJsonPath('conflict', 'professional')
        ->assertJsonPath('suggestions', []);
});

it('retorna 422 quando o agendamento tem menos de 1h de antecedência', function (): void {
    Passport::actingAs($this->receptionist);

    $this->postJson('/api/v1/appointments', [
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->procedure->id,
        'room_id' => $this->room->id,
        'starts_at' => Carbon::now()->addMinutes(30)->toIso8601String(),
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('starts_at', 'details');
});

it('retorna 422 ao referenciar profissional de outra clínica', function (): void {
    $otherClinic = Clinic::factory()->create();
    $foreignProfessional = User::factory()->create(['clinic_id' => $otherClinic->id]);

    Passport::actingAs($this->receptionist);

    $this->postJson('/api/v1/appointments', [
        'client_id' => $this->client->id,
        'professional_id' => $foreignProfessional->id,
        'procedure_id' => $this->procedure->id,
        'room_id' => $this->room->id,
        'starts_at' => $this->slotStart->toIso8601String(),
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('professional_id', 'details');
});

it('retorna 403 para usuário com papel client', function (): void {
    $this->client->assignRole('client');
    Passport::actingAs($this->client);

    $this->postJson('/api/v1/appointments', [
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->procedure->id,
        'room_id' => $this->room->id,
        'starts_at' => $this->slotStart->toIso8601String(),
    ])->assertForbidden();
});

// ─── GET /api/v1/appointments/availability ───────────────────────────────────

it('lista slots livres e exclui horários já ocupados pelo profissional', function (): void {
    bookExisting(); // ocupa 10:00-11:00

    Passport::actingAs($this->receptionist);

    $response = $this->getJson('/api/v1/appointments/availability?'.http_build_query([
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->procedure->id,
        'date' => $this->slotStart->format('Y-m-d'),
    ]))->assertOk()->assertJsonStructure(['data']);

    $slots = $response->json('data');
    // Slots devolvidos no fuso local da clínica: 10:00 local ocupado, 08:00 livre.
    $busy = localSlot(10, 0);

    expect($slots)->not->toContain($busy)
        ->and($slots)->toContain(localSlot(8, 0));
});

// ─── PATCH /api/v1/appointments/{id}/confirm ─────────────────────────────────

it('confirma o agendamento pendente devolvendo o recurso com as relações e persistindo o novo status', function (): void {
    $appointment = bookExisting();

    Passport::actingAs($this->receptionist);

    $response = $this->patchJson("/api/v1/appointments/{$appointment->id}/confirm")
        ->assertOk()
        ->assertJsonPath('data.id', $appointment->id)
        ->assertJsonPath('data.status', 'confirmed')
        ->assertJsonPath('data.client.id', $this->client->id)
        ->assertJsonPath('data.professional.id', $this->professional->id)
        ->assertJsonPath('data.procedure.id', $this->procedure->id)
        ->assertJsonPath('data.room.id', $this->room->id);

    // Confirmar não remarca: o horário reservado segue o mesmo.
    expect($response->json('data.starts_at'))->toBe($appointment->starts_at->toISOString())
        ->and($response->json('data.ends_at'))->toBe($appointment->ends_at->toISOString());

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'status' => AppointmentStatus::Confirmed->value,
    ]);
});

it('recusa a confirmação de agendamento que já saiu do estado pendente explicando o motivo', function (AppointmentStatus $status): void {
    $appointment = bookExisting(['status' => $status]);

    Passport::actingAs($this->receptionist);

    $response = $this->patchJson("/api/v1/appointments/{$appointment->id}/confirm")
        ->assertUnprocessable()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('status', 'details');

    expect($response->json('details.status.0'))
        ->toBe('Apenas agendamentos pendentes podem ser confirmados.');

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'status' => $status->value,
    ]);
})->with([
    'confirmado' => AppointmentStatus::Confirmed,
    'em atendimento' => AppointmentStatus::InProgress,
    'concluído' => AppointmentStatus::Completed,
    'cancelado' => AppointmentStatus::Cancelled,
    'falta' => AppointmentStatus::NoShow,
]);

it('não confirma agendamento de outra clínica nem devolve dados dele', function (): void {
    $otherClinic = Clinic::factory()->create();
    $foreignClient = User::factory()->create([
        'clinic_id' => $otherClinic->id,
        'name' => 'Paciente de Outra Clinica',
    ]);
    $foreign = Appointment::factory()->create([
        'clinic_id' => $otherClinic->id,
        'client_id' => $foreignClient->id,
        'professional_id' => User::factory()->create(['clinic_id' => $otherClinic->id])->id,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $otherClinic->id])->id,
        'room_id' => Room::factory()->create(['clinic_id' => $otherClinic->id])->id,
        'starts_at' => $this->slotStart,
        'ends_at' => $this->slotStart->copy()->addMinutes(60),
        'status' => AppointmentStatus::Pending,
    ]);

    Passport::actingAs($this->receptionist);

    $this->patchJson("/api/v1/appointments/{$foreign->id}/confirm")
        ->assertNotFound()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'NOT_FOUND')
        ->assertJsonMissingPath('data')
        ->assertDontSee('Paciente de Outra Clinica');

    $this->assertDatabaseHas('appointments', [
        'id' => $foreign->id,
        'status' => AppointmentStatus::Pending->value,
    ]);
});

it('registra a confirmação no log de auditoria com autor e horário sem guardar coluna no agendamento', function (): void {
    $appointment = bookExisting();
    $confirmedAt = Carbon::now()->addMinutes(5)->startOfSecond();
    Carbon::setTestNow($confirmedAt);

    Passport::actingAs($this->receptionist);

    $response = $this->patchJson("/api/v1/appointments/{$appointment->id}/confirm")->assertOk();

    $activity = Activity::query()
        ->where('subject_id', $appointment->id)
        ->latest('id')
        ->first();

    expect($activity)->not->toBeNull()
        ->and($activity->subject_type)->toBe($appointment->getMorphClass())
        ->and($activity->properties['old']['status'])->toBe('pending')
        ->and($activity->properties['attributes']['status'])->toBe('confirmed')
        ->and($activity->causer_id)->toBe($this->receptionist->id)
        ->and($activity->created_at->toDateTimeString())->toBe($confirmedAt->toDateTimeString());

    // O autor e o horário vivem só no log: o agendamento não ganha campo próprio.
    expect(Schema::hasColumn('appointments', 'confirmed_at'))->toBeFalse()
        ->and(Schema::hasColumn('appointments', 'confirmed_by'))->toBeFalse()
        ->and(array_keys($response->json('data')))->not->toContain('confirmed_at')
        ->and(array_keys($response->json('data')))->not->toContain('confirmed_by');
});

it('permite a confirmação aos papéis de gestão e de recepção', function (string $role): void {
    $actor = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $actor->assignRole($role);
    $appointment = bookExisting();

    Passport::actingAs($actor);

    $this->patchJson("/api/v1/appointments/{$appointment->id}/confirm")
        ->assertOk()
        ->assertJsonPath('data.status', 'confirmed');
})->with(['admin', 'owner', 'receptionist']);

it('devolve 403 na confirmação para papéis sem acesso à agenda', function (string $role): void {
    $actor = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $actor->assignRole($role);
    $appointment = bookExisting();

    Passport::actingAs($actor);

    $this->patchJson("/api/v1/appointments/{$appointment->id}/confirm")
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN');

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'status' => AppointmentStatus::Pending->value,
    ]);
})->with(['professional', 'client']);

// ─── PATCH /api/v1/appointments/{id}/cancel ──────────────────────────────────

it('cancela agendamento com motivo e não marca como tardio quando há antecedência', function (): void {
    $appointment = bookExisting(['starts_at' => Carbon::now()->addDays(3), 'ends_at' => Carbon::now()->addDays(3)->addHour()]);

    Passport::actingAs($this->receptionist);

    $this->patchJson("/api/v1/appointments/{$appointment->id}/cancel", ['reason' => 'Cliente remarcou'])
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled')
        ->assertJsonPath('data.late_cancellation', false);

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'cancellation_reason' => 'Cliente remarcou',
        'late_cancellation' => false,
    ]);
});

it('marca late_cancellation quando cancelado com menos de 2h de antecedência', function (): void {
    $startsAt = Carbon::now()->addHour();
    $appointment = bookExisting(['starts_at' => $startsAt, 'ends_at' => $startsAt->copy()->addHour()]);

    Passport::actingAs($this->receptionist);

    $this->patchJson("/api/v1/appointments/{$appointment->id}/cancel", ['reason' => 'Faltou'])
        ->assertOk()
        ->assertJsonPath('data.late_cancellation', true);
});

it('retorna 422 ao cancelar sem motivo', function (): void {
    $appointment = bookExisting(['starts_at' => Carbon::now()->addDays(3), 'ends_at' => Carbon::now()->addDays(3)->addHour()]);

    Passport::actingAs($this->receptionist);

    $this->patchJson("/api/v1/appointments/{$appointment->id}/cancel", [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('reason', 'details');
});

it('registra a mudança de status como texto legível no log de auditoria ao cancelar', function (): void {
    $appointment = bookExisting(['starts_at' => Carbon::now()->addDays(3), 'ends_at' => Carbon::now()->addDays(3)->addHour()]);

    Passport::actingAs($this->receptionist);

    $this->patchJson("/api/v1/appointments/{$appointment->id}/cancel", ['reason' => 'Cliente remarcou'])
        ->assertOk();

    $activity = Activity::query()
        ->where('subject_id', $appointment->id)
        ->latest('id')
        ->first();

    expect($activity)->not->toBeNull()
        ->and($activity->properties['attributes']['status'])->toBe('cancelled')
        ->and($activity->properties['old']['status'])->toBe('pending');
});

it('registra motivo, marcação de cancelamento tardio e instante do cancelamento na trilha ao cancelar', function (): void {
    $startsAt = Carbon::now()->addHour();
    $appointment = bookExisting(['starts_at' => $startsAt, 'ends_at' => $startsAt->copy()->addHour()]);

    Passport::actingAs($this->receptionist);

    $this->patchJson("/api/v1/appointments/{$appointment->id}/cancel", ['reason' => 'Cliente faltou'])
        ->assertOk();

    $properties = Activity::query()
        ->where('subject_id', $appointment->id)
        ->latest('id')
        ->first()
        ->properties;

    expect($properties['old']['cancellation_reason'])->toBeNull()
        ->and($properties['attributes']['cancellation_reason'])->toBe('Cliente faltou')
        ->and($properties['old']['late_cancellation'])->toBeFalse()
        ->and($properties['attributes']['late_cancellation'])->toBeTrue()
        ->and($properties['old']['cancelled_at'])->toBeNull()
        ->and($properties['attributes']['cancelled_at'])->not->toBeNull();
});

it('cancela agendamento já confirmado devolvendo o horário para a agenda', function (): void {
    $startsAt = Carbon::now()->addDays(3);
    $appointment = bookExisting([
        'status' => AppointmentStatus::Confirmed,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->copy()->addHour(),
    ]);

    Passport::actingAs($this->receptionist);

    $this->patchJson("/api/v1/appointments/{$appointment->id}/cancel", ['reason' => 'Cliente desistiu'])
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'status' => AppointmentStatus::Cancelled->value,
        'cancellation_reason' => 'Cliente desistiu',
    ]);
});

it('recusa o cancelamento de agendamento que já começou ou foi encerrado explicando o motivo', function (AppointmentStatus $status): void {
    $startsAt = Carbon::now()->addDays(3);
    $appointment = bookExisting([
        'status' => $status,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->copy()->addHour(),
    ]);

    Passport::actingAs($this->receptionist);

    $response = $this->patchJson("/api/v1/appointments/{$appointment->id}/cancel", ['reason' => 'Cliente remarcou'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('status', 'details');

    expect($response->json('details.status.0'))
        ->toBe('Apenas agendamentos pendentes ou confirmados podem ser cancelados.');

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'status' => $status->value,
        'cancellation_reason' => null,
    ]);
})->with([
    'em atendimento' => AppointmentStatus::InProgress,
    'concluído' => AppointmentStatus::Completed,
    'cancelado' => AppointmentStatus::Cancelled,
    'falta' => AppointmentStatus::NoShow,
]);

it('retorna 404 ao cancelar agendamento inexistente', function (): void {
    Passport::actingAs($this->receptionist);

    $this->patchJson('/api/v1/appointments/'.fake()->uuid().'/cancel', ['reason' => 'Teste'])
        ->assertNotFound();
});

// ─── PATCH /api/v1/appointments/{id}/check-in ────────────────────────────────

it('inicia o atendimento movendo o status para in_progress', function (): void {
    $appointment = bookExisting();

    Passport::actingAs($this->receptionist);

    $this->patchJson("/api/v1/appointments/{$appointment->id}/check-in")
        ->assertOk()
        ->assertJsonPath('data.status', 'in_progress');
});

it('inicia o atendimento de agendamento já confirmado pelo cliente', function (): void {
    $appointment = bookExisting(['status' => AppointmentStatus::Confirmed]);

    Passport::actingAs($this->receptionist);

    $this->patchJson("/api/v1/appointments/{$appointment->id}/check-in")
        ->assertOk()
        ->assertJsonPath('data.status', 'in_progress');

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'status' => AppointmentStatus::InProgress->value,
    ]);
});

it('recusa o check-in de agendamento que já começou ou foi encerrado explicando o motivo', function (AppointmentStatus $status): void {
    $appointment = bookExisting(['status' => $status]);

    Passport::actingAs($this->receptionist);

    $response = $this->patchJson("/api/v1/appointments/{$appointment->id}/check-in")
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('status', 'details');

    expect($response->json('details.status.0'))
        ->toBe('Apenas agendamentos pendentes ou confirmados podem iniciar atendimento.');

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'status' => $status->value,
    ]);
})->with([
    'em atendimento' => AppointmentStatus::InProgress,
    'concluído' => AppointmentStatus::Completed,
    'cancelado' => AppointmentStatus::Cancelled,
    'falta' => AppointmentStatus::NoShow,
]);

function bookPastAppointment(array $overrides = []): Appointment
{
    $appointment = bookExisting($overrides);

    test()->travelTo($appointment->starts_at->copy()->addMinutes(10));

    return $appointment;
}

it('marca falta no agendamento pendente que já começou devolvendo o recurso e persistindo o status', function (): void {
    $appointment = bookPastAppointment();

    Passport::actingAs($this->receptionist);

    $response = $this->patchJson("/api/v1/appointments/{$appointment->id}/no-show")
        ->assertOk()
        ->assertJsonPath('data.id', $appointment->id)
        ->assertJsonPath('data.status', 'no_show')
        ->assertJsonPath('data.client.id', $this->client->id)
        ->assertJsonPath('data.professional.id', $this->professional->id)
        ->assertJsonPath('data.procedure.id', $this->procedure->id)
        ->assertJsonPath('data.room.id', $this->room->id);

    // Marcar falta não remarca: o horário reservado continua registrado.
    expect($response->json('data.starts_at'))->toBe($appointment->starts_at->toISOString());

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'status' => AppointmentStatus::NoShow->value,
    ]);
});

it('marca falta no agendamento que o cliente havia confirmado', function (): void {
    $appointment = bookPastAppointment(['status' => AppointmentStatus::Confirmed]);

    Passport::actingAs($this->receptionist);

    $this->patchJson("/api/v1/appointments/{$appointment->id}/no-show")
        ->assertOk()
        ->assertJsonPath('data.status', 'no_show');

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'status' => AppointmentStatus::NoShow->value,
    ]);
});

it('recusa a falta em agendamento já encerrado ou em andamento explicando o motivo', function (AppointmentStatus $status): void {
    $appointment = bookPastAppointment(['status' => $status]);

    Passport::actingAs($this->receptionist);

    $response = $this->patchJson("/api/v1/appointments/{$appointment->id}/no-show")
        ->assertUnprocessable()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('status', 'details');

    expect($response->json('details.status.0'))
        ->toBe('Apenas agendamentos pendentes ou confirmados podem ser marcados como falta.');

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'status' => $status->value,
    ]);
})->with([
    'em atendimento' => AppointmentStatus::InProgress,
    'concluído' => AppointmentStatus::Completed,
    'cancelado' => AppointmentStatus::Cancelled,
    'falta' => AppointmentStatus::NoShow,
]);

it('recusa a falta antes do início do atendimento com mensagem distinta da de estado inválido', function (): void {
    $appointment = bookExisting();

    Passport::actingAs($this->receptionist);

    $response = $this->patchJson("/api/v1/appointments/{$appointment->id}/no-show")
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('status', 'details');

    expect($response->json('details.status.0'))
        ->toBe('Só é possível marcar falta depois do horário de início do atendimento.');

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'status' => AppointmentStatus::Pending->value,
    ]);
});

it('recusa a falta no minuto anterior ao início e aceita a partir dele', function (): void {
    $appointment = bookExisting();

    Passport::actingAs($this->receptionist);

    test()->travelTo($appointment->starts_at->copy()->subMinute());

    $this->patchJson("/api/v1/appointments/{$appointment->id}/no-show")
        ->assertUnprocessable();

    test()->travelTo($appointment->starts_at->copy()->addSecond());

    $this->patchJson("/api/v1/appointments/{$appointment->id}/no-show")
        ->assertOk()
        ->assertJsonPath('data.status', 'no_show');
});

it('não marca falta em agendamento de outra clínica nem devolve dados dele', function (): void {
    $otherClinic = Clinic::factory()->create();
    $foreignClient = User::factory()->create([
        'clinic_id' => $otherClinic->id,
        'name' => 'Paciente de Outra Clinica',
    ]);
    $foreign = Appointment::factory()->create([
        'clinic_id' => $otherClinic->id,
        'client_id' => $foreignClient->id,
        'professional_id' => User::factory()->create(['clinic_id' => $otherClinic->id])->id,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $otherClinic->id])->id,
        'room_id' => Room::factory()->create(['clinic_id' => $otherClinic->id])->id,
        'starts_at' => $this->slotStart,
        'ends_at' => $this->slotStart->copy()->addMinutes(60),
        'status' => AppointmentStatus::Pending,
    ]);

    test()->travelTo($this->slotStart->copy()->addMinutes(10));

    Passport::actingAs($this->receptionist);

    $this->patchJson("/api/v1/appointments/{$foreign->id}/no-show")
        ->assertNotFound()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'NOT_FOUND')
        ->assertJsonMissingPath('data')
        ->assertDontSee('Paciente de Outra Clinica');

    $this->assertDatabaseHas('appointments', [
        'id' => $foreign->id,
        'status' => AppointmentStatus::Pending->value,
    ]);
});

it('retorna 403 ao marcar falta com papel client', function (): void {
    $appointment = bookPastAppointment();

    $this->client->assignRole('client');
    Passport::actingAs($this->client);

    $this->patchJson("/api/v1/appointments/{$appointment->id}/no-show")
        ->assertForbidden();

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'status' => AppointmentStatus::Pending->value,
    ]);
});

it('libera o restante da janela do faltoso para encaixar outro cliente nos mesmos recursos', function (): void {
    // Procedimento longo: é nele que a liberação tem efeito prático. Constatada
    // a falta logo após o início, sobram horas da janela reservada, e o encaixe
    // ainda respeita a antecedência mínima — o que num procedimento de uma hora
    // nunca aconteceria.
    $longProcedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'duration_minutes' => 180,
        'equipment_id' => null,
    ]);
    enableProfessionals($longProcedure, $this->professional);

    $appointment = bookExisting([
        'procedure_id' => $longProcedure->id,
        'ends_at' => $this->slotStart->copy()->addMinutes(180),
    ]);

    $walkIn = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $encaixe = $this->slotStart->copy()->addMinutes(90);

    Passport::actingAs($this->receptionist);

    // Enquanto o faltoso ocupa a agenda, o encaixe esbarra nos mesmos recursos.
    $this->postJson('/api/v1/appointments', [
        'client_id' => $walkIn->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $longProcedure->id,
        'room_id' => $this->room->id,
        'starts_at' => $encaixe->toIso8601String(),
    ])->assertStatus(409);

    test()->travelTo($appointment->starts_at->copy()->addMinutes(10));

    $this->patchJson("/api/v1/appointments/{$appointment->id}/no-show")->assertOk();

    $this->postJson('/api/v1/appointments', [
        'client_id' => $walkIn->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $longProcedure->id,
        'room_id' => $this->room->id,
        'starts_at' => $encaixe->toIso8601String(),
    ])->assertCreated();
});

it('mantém o agendamento marcado como falta na listagem da agenda', function (): void {
    $appointment = bookPastAppointment();

    Passport::actingAs($this->receptionist);

    $this->patchJson("/api/v1/appointments/{$appointment->id}/no-show")->assertOk();

    $this->getJson('/api/v1/appointments?date='.$appointment->starts_at->format('Y-m-d'))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $appointment->id)
        ->assertJsonPath('data.0.status', 'no_show');
});

// ─── Conflitos combinados (recursos compartilhados) ──────────────────────────

it('retorna conflict=professional quando profissional, sala e equipamento conflitam juntos', function (): void {
    $procedureWithEquipment = enableProfessionals(EquipmentReservations::require(Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'duration_minutes' => 60,
    ]), $this->equipment), $this->professional);

    // Mesmo profissional, mesma sala e mesmo equipamento já ocupados no horário.
    EquipmentReservations::reserve(bookExisting([
        'procedure_id' => $procedureWithEquipment->id,
    ]), $this->equipment);

    Passport::actingAs($this->receptionist);

    $this->postJson('/api/v1/appointments', [
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $procedureWithEquipment->id,
        'room_id' => $this->room->id,
        'starts_at' => $this->slotStart->copy()->addMinutes(30)->toIso8601String(),
    ])
        ->assertStatus(409)
        ->assertJsonPath('conflict', 'professional');
});

it('retorna conflict=room quando sala e equipamento conflitam com outro profissional', function (): void {
    $procedureWithEquipment = enableProfessionals(EquipmentReservations::require(Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'duration_minutes' => 60,
    ]), $this->equipment), $this->professional);
    $otherProfessional = User::factory()->create(['clinic_id' => $this->clinic->id]);
    $otherProfessional->assignRole('professional');

    // Sala e equipamento compartilhados, ocupados por outro profissional.
    EquipmentReservations::reserve(bookExisting([
        'professional_id' => $otherProfessional->id,
        'procedure_id' => $procedureWithEquipment->id,
    ]), $this->equipment);

    Passport::actingAs($this->receptionist);

    $this->postJson('/api/v1/appointments', [
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $procedureWithEquipment->id,
        'room_id' => $this->room->id,
        'starts_at' => $this->slotStart->copy()->addMinutes(30)->toIso8601String(),
    ])
        ->assertStatus(409)
        ->assertJsonPath('conflict', 'room');
});

it('libera o horário quando o agendamento que o ocupava é removido', function (): void {
    // Não há endpoint de remoção de agendamento: o soft-delete é provocado pelo model.
    bookExisting()->delete(); // ocupava 10:00-11:00

    Passport::actingAs($this->receptionist);

    // Agendamento removido não ocupa horário: mesmos profissional, sala e horário.
    $this->postJson('/api/v1/appointments', [
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->procedure->id,
        'room_id' => $this->room->id,
        'starts_at' => $this->slotStart->toIso8601String(),
    ])->assertCreated();
});

it('libera o equipamento quando o agendamento que o usava é removido', function (): void {
    $procedureWithEquipment = enableProfessionals(EquipmentReservations::require(Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'duration_minutes' => 60,
    ]), $this->equipment), $this->professional);
    $otherProfessional = User::factory()->create(['clinic_id' => $this->clinic->id]);
    $otherProfessional->assignRole('professional');
    $otherRoom = Room::factory()->create(['clinic_id' => $this->clinic->id]);

    EquipmentReservations::reserve(bookExisting([
        'professional_id' => $otherProfessional->id,
        'room_id' => $otherRoom->id,
        'procedure_id' => $procedureWithEquipment->id,
    ]), $this->equipment)->delete();

    Passport::actingAs($this->receptionist);

    $this->postJson('/api/v1/appointments', [
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $procedureWithEquipment->id,
        'room_id' => $this->room->id,
        'starts_at' => $this->slotStart->toIso8601String(),
    ])->assertCreated();
});

it('permite horários adjacentes sem sobreposição nos mesmos recursos', function (): void {
    bookExisting(); // ocupa 10:00-11:00

    Passport::actingAs($this->receptionist);

    // Mesmo profissional e mesma sala imediatamente após o término: sem conflito.
    $this->postJson('/api/v1/appointments', [
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->procedure->id,
        'room_id' => $this->room->id,
        'starts_at' => $this->slotStart->copy()->addMinutes(60)->toIso8601String(),
    ])->assertCreated();
});

// ─── Cobertura de bordas restantes ───────────────────────────────────────────

it('retorna 404 no check-in de agendamento inexistente', function (): void {
    Passport::actingAs($this->receptionist);

    $this->patchJson('/api/v1/appointments/'.fake()->uuid().'/check-in')
        ->assertNotFound();
});

it('disponibilidade exclui slots com o equipamento ocupado por outro profissional', function (): void {
    $procedureWithEquipment = enableProfessionals(EquipmentReservations::require(Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'duration_minutes' => 60,
    ]), $this->equipment), $this->professional);
    $otherProfessional = User::factory()->create(['clinic_id' => $this->clinic->id]);
    $otherProfessional->assignRole('professional');
    $otherRoom = Room::factory()->create(['clinic_id' => $this->clinic->id]);

    // Equipamento em uso por outro profissional em outra sala às 10:00.
    EquipmentReservations::reserve(bookExisting([
        'professional_id' => $otherProfessional->id,
        'room_id' => $otherRoom->id,
        'procedure_id' => $procedureWithEquipment->id,
    ]), $this->equipment);

    Passport::actingAs($this->receptionist);

    $slots = $this->getJson('/api/v1/appointments/availability?'.http_build_query([
        'professional_id' => $this->professional->id,
        'procedure_id' => $procedureWithEquipment->id,
        'date' => $this->slotStart->format('Y-m-d'),
    ]))->assertOk()->json('data');

    expect($slots)->not->toContain(localSlot(10, 0))
        ->and($slots)->toContain(localSlot(8, 0));
});

it('expõe os prontuários do atendimento pela relação records', function (): void {
    $appointment = bookExisting(['status' => AppointmentStatus::InProgress]);

    ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $appointment->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
    ]);

    expect($appointment->records)->toHaveCount(1);
});
