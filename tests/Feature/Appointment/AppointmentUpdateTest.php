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

    $this->procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'duration_minutes' => 60,
        'price' => 200.00,
        'equipment_id' => null,
    ]);

    $this->procedure->professionals()->attach($this->professional->id);
});

/**
 * Instante UTC gravado na coluna a partir do relógio local da clínica
 * (America/Sao_Paulo, -03:00) no dia de referência dos testes.
 */
function utcAt(int $hour, int $minute = 0, string $date = '2026-09-10'): Carbon
{
    return Carbon::parse($date.' 00:00:00', 'America/Sao_Paulo')->setTime($hour, $minute)->utc();
}

/**
 * Horário local da clínica convertido para UTC em ISO 8601 com Z — formato em que
 * as sugestões do 409 são devolvidas.
 */
function clinicIso(int $hour, int $minute = 0, string $date = '2026-09-10'): string
{
    return Carbon::parse($date.' 00:00:00', 'America/Sao_Paulo')->setTime($hour, $minute)->toISOString();
}

/**
 * Agendamento já existente na clínica do teste. `$hour` é o relógio local.
 *
 * @param  array<string, mixed>  $overrides
 */
function bookedAt(int $hour, int $durationMinutes = 60, array $overrides = []): Appointment
{
    /** @var TestCase $test */
    $test = test();

    $startsAt = utcAt($hour);

    return Appointment::factory()->create(array_merge([
        'clinic_id' => $test->clinic->id,
        'client_id' => $test->patient->id,
        'professional_id' => $test->professional->id,
        'procedure_id' => $test->procedure->id,
        'room_id' => $test->room->id,
        'equipment_id' => null,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->copy()->addMinutes($durationMinutes),
        'status' => AppointmentStatus::Pending,
        'price' => 200.00,
        'notes' => null,
    ], $overrides));
}

/**
 * PUT autenticado como recepcionista, com o payload completo do agendamento e
 * os recursos padrão do teste como base.
 *
 * @param  array<string, mixed>  $overrides
 */
function putAppointment(Appointment $appointment, array $overrides = []): TestResponse
{
    /** @var TestCase $test */
    $test = test();

    Passport::actingAs($test->receptionist);

    return $test->putJson("/api/v1/appointments/{$appointment->id}", array_merge([
        'professional_id' => $test->professional->id,
        'procedure_id' => $test->procedure->id,
        'room_id' => $test->room->id,
        'starts_at' => $appointment->starts_at->copy()->setTimezone('America/Sao_Paulo')->format('Y-m-d\TH:i:s'),
    ], $overrides));
}

/**
 * Procedimento de 60 min que exige um equipamento portátil — sem sala fixa, ele
 * é compatível com qualquer sala ativa, o que permite disputar o equipamento sem
 * esbarrar antes no conflito de sala.
 */
function procedureWithPortableEquipment(): Procedure
{
    /** @var TestCase $test */
    $test = test();

    $equipment = Equipment::factory()->create([
        'clinic_id' => $test->clinic->id,
        'room_id' => null,
    ]);

    $procedure = EquipmentReservations::require(Procedure::factory()->create([
        'clinic_id' => $test->clinic->id,
        'duration_minutes' => 60,
        'price' => 200.00,
    ]), $equipment);

    $procedure->professionals()->attach($test->professional->id);

    return $procedure;
}

// ─── Caminho feliz e recálculo da troca de procedimento ──────────────────────

it('troca procedimento, sala e observações recalculando término, preço e equipamento sem mexer no paciente', function (): void {
    $appointment = bookedAt(10);

    $equipmentRoom = Room::factory()->create(['clinic_id' => $this->clinic->id]);
    $equipment = Equipment::factory()->create([
        'clinic_id' => $this->clinic->id,
        'room_id' => $equipmentRoom->id,
    ]);
    $longerProcedure = EquipmentReservations::require(Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'duration_minutes' => 90,
        'price' => 350.00,
        'equipment_id' => $equipment->id,
    ]), $equipment);
    $longerProcedure->professionals()->attach($this->professional->id);

    $otherPatient = User::factory()->create(['clinic_id' => $this->clinic->id]);

    $response = putAppointment($appointment, [
        'procedure_id' => $longerProcedure->id,
        'room_id' => $equipmentRoom->id,
        'notes' => 'Cliente pediu o procedimento mais longo.',
        // O paciente não muda na edição: client_id no corpo é ignorado.
        'client_id' => $otherPatient->id,
    ])->assertOk();

    // A resposta precisa refletir o procedimento e a sala novos — não os que
    // estavam carregados antes da atualização.
    $response
        ->assertJsonPath('data.id', $appointment->id)
        ->assertJsonPath('data.procedure.id', $longerProcedure->id)
        ->assertJsonPath('data.procedure.duration_minutes', 90)
        ->assertJsonPath('data.room.id', $equipmentRoom->id)
        ->assertJsonPath('data.client_id', $this->patient->id);

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'client_id' => $this->patient->id,
        'procedure_id' => $longerProcedure->id,
        'room_id' => $equipmentRoom->id,
        'price' => '350.00',
        'notes' => 'Cliente pediu o procedimento mais longo.',
        // 10:00 local + 90 min = 11:30 local = 14:30 UTC.
        'starts_at' => utcAt(10)->format('Y-m-d H:i:s'),
        'ends_at' => utcAt(11, 30)->format('Y-m-d H:i:s'),
    ]);

    $this->assertDatabaseHas('appointment_equipment', [
        'appointment_id' => $appointment->id,
        'equipment_id' => $equipment->id,
        'starts_at' => utcAt(10)->format('Y-m-d H:i:s'),
        'ends_at' => utcAt(11, 30)->format('Y-m-d H:i:s'),
        'occupies_agenda' => true,
    ]);
});

// ─── Auto-conflito (ignoreId) ────────────────────────────────────────────────

it('não conflita consigo mesmo ao reenviar os mesmos recursos e horário mudando só as observações', function (): void {
    $appointment = bookedAt(10, overrides: ['status' => AppointmentStatus::Confirmed]);

    putAppointment($appointment, ['notes' => 'Confirmado por telefone.'])
        ->assertOk()
        // Sem mudança de horário o status confirmado é preservado.
        ->assertJsonPath('data.status', 'confirmed')
        ->assertJsonPath('data.notes', 'Confirmado por telefone.');
});

// ─── Estados que não podem ser editados ──────────────────────────────────────

it('recusa a edição de agendamento em estado não editável explicando o motivo', function (AppointmentStatus $status, string $reason): void {
    $appointment = bookedAt(10, overrides: ['status' => $status]);

    $response = putAppointment($appointment, ['notes' => 'Tentativa de edição.'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('status', 'details');

    expect($response->json('details.status.0'))->toBe($reason);
})->with([
    'em atendimento' => [AppointmentStatus::InProgress, 'Agendamento em atendimento não pode ser editado.'],
    'concluído' => [AppointmentStatus::Completed, 'Agendamento concluído não pode ser editado.'],
    'cancelado' => [AppointmentStatus::Cancelled, 'Agendamento cancelado não pode ser editado.'],
    'falta' => [AppointmentStatus::NoShow, 'Agendamento marcado como falta não pode ser editado.'],
]);

it('edita o agendamento pendente que já ocorreu, remarcando-o para um horário futuro', function (): void {
    // Ontem às 10:00 local — pendente, mas no passado.
    $startsAt = utcAt(10, date: '2026-09-08');
    $appointment = bookedAt(10, overrides: [
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->copy()->addHour(),
    ]);

    putAppointment($appointment, [
        'starts_at' => clinicIso(15),
    ])->assertOk();

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'starts_at' => utcAt(15)->format('Y-m-d H:i:s'),
    ]);
});

// ─── Isolamento entre clínicas ───────────────────────────────────────────────

it('devolve 404 ao editar agendamento de outra clínica', function (): void {
    $otherClinic = Clinic::factory()->create();
    $foreign = Appointment::factory()->create([
        'clinic_id' => $otherClinic->id,
        'client_id' => User::factory()->create(['clinic_id' => $otherClinic->id])->id,
        'professional_id' => User::factory()->create(['clinic_id' => $otherClinic->id])->id,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $otherClinic->id])->id,
        'room_id' => Room::factory()->create(['clinic_id' => $otherClinic->id])->id,
        'starts_at' => utcAt(10),
        'ends_at' => utcAt(11),
        'status' => AppointmentStatus::Pending,
    ]);

    putAppointment($foreign, ['notes' => 'Invasão de tenant.'])
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');

    $this->assertDatabaseMissing('appointments', [
        'id' => $foreign->id,
        'notes' => 'Invasão de tenant.',
    ]);
});

// ─── Status no reagendamento ─────────────────────────────────────────────────

it('devolve o agendamento confirmado para pendente quando o horário muda e desloca o término', function (): void {
    $appointment = bookedAt(10, overrides: ['status' => AppointmentStatus::Confirmed]);

    putAppointment($appointment, ['starts_at' => '2026-09-10T14:00:00'])
        ->assertOk()
        ->assertJsonPath('data.status', 'pending');

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'starts_at' => utcAt(14)->format('Y-m-d H:i:s'),
        'ends_at' => utcAt(15)->format('Y-m-d H:i:s'),
    ]);
});

it('devolve para pendente o agendamento confirmado pelo endpoint de confirmação quando o horário muda', function (): void {
    $appointment = bookedAt(10);

    Passport::actingAs($this->receptionist);

    $this->patchJson("/api/v1/appointments/{$appointment->id}/confirm")
        ->assertOk()
        ->assertJsonPath('data.status', 'confirmed');

    putAppointment($appointment, ['starts_at' => '2026-09-10T14:00:00'])
        ->assertOk()
        ->assertJsonPath('data.status', 'pending');

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'status' => AppointmentStatus::Pending->value,
        'starts_at' => utcAt(14)->format('Y-m-d H:i:s'),
    ]);
});

// ─── Conflito de recursos e sugestões ────────────────────────────────────────

it('devolve 409 conflict=professional com sugestões ao reagendar sobre outro compromisso do profissional', function (): void {
    $appointment = bookedAt(10);
    $otherRoom = Room::factory()->create(['clinic_id' => $this->clinic->id]);
    // Mesmo profissional ocupado das 14:00 às 15:00 em outra sala.
    bookedAt(14, overrides: [
        'room_id' => $otherRoom->id,
        'client_id' => User::factory()->create(['clinic_id' => $this->clinic->id])->id,
    ]);

    $response = putAppointment($appointment, ['starts_at' => '2026-09-10T14:00:00'])
        ->assertStatus(409)
        ->assertJsonPath('code', 'RESOURCE_CONFLICT')
        ->assertJsonPath('conflict', 'professional');

    expect($response->json('suggestions'))->not->toBeEmpty()
        ->and(array_keys($response->json()))->toBe(['error', 'code', 'message', 'conflict', 'suggestions']);

    // Nada foi alterado: o agendamento continua às 10:00.
    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'starts_at' => utcAt(10)->format('Y-m-d H:i:s'),
    ]);
});

it('sugere no 409 o horário que o próprio agendamento ocupa hoje', function (): void {
    // O agendamento editado ocupa 11:00–12:00; ao tentar antecipar para 09:00
    // encontra a sala ocupada por outro profissional das 09:00 às 10:00.
    $appointment = bookedAt(11);

    $otherProfessional = User::factory()->create(['clinic_id' => $this->clinic->id]);

    $otherProfessional->assignRole('professional');
    bookedAt(9, overrides: [
        'professional_id' => $otherProfessional->id,
        'client_id' => User::factory()->create(['clinic_id' => $this->clinic->id])->id,
    ]);

    $response = putAppointment($appointment, ['starts_at' => '2026-09-10T09:00:00'])
        ->assertStatus(409)
        ->assertJsonPath('conflict', 'room');

    // O horário atual do próprio agendamento (11:00) e os que só ele bloqueia
    // (10:30) continuam disponíveis para ele mesmo.
    expect($response->json('suggestions'))->toBe([
        clinicIso(10, 0),
        clinicIso(10, 30),
        clinicIso(11, 0),
    ]);
});

it('devolve 409 conflict=equipment com sugestões quando só o equipamento está ocupado no novo horário', function (): void {
    $procedure = procedureWithPortableEquipment();

    $equipment = $procedure->equipment()->sole();

    $appointment = EquipmentReservations::reserve(bookedAt(10, overrides: [
        'procedure_id' => $procedure->id,
    ]), $equipment);

    // Rival das 14:00 às 15:00: outro profissional, outra sala — o único recurso
    // disputado é o equipamento.
    EquipmentReservations::reserve(bookedAt(14, overrides: [
        'client_id' => User::factory()->create(['clinic_id' => $this->clinic->id])->id,
        'professional_id' => User::factory()->create(['clinic_id' => $this->clinic->id])->id,
        'room_id' => Room::factory()->create(['clinic_id' => $this->clinic->id])->id,
        'procedure_id' => $procedure->id,
    ]), $equipment);

    $freeRoom = Room::factory()->create(['clinic_id' => $this->clinic->id]);

    $response = putAppointment($appointment, [
        'procedure_id' => $procedure->id,
        'room_id' => $freeRoom->id,
        'starts_at' => '2026-09-10T14:00:00',
    ])
        ->assertStatus(409)
        ->assertJsonPath('code', 'RESOURCE_CONFLICT')
        ->assertJsonPath('conflict', 'equipment')
        ->assertJsonPath('message', 'O equipamento necessário está em uso nesse horário.');

    // Sugestões a partir do horário pedido, já livres do equipamento ocupado até
    // as 15:00.
    expect($response->json('suggestions'))->toBe([
        clinicIso(15, 0),
        clinicIso(15, 30),
        clinicIso(16, 0),
    ]);

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'starts_at' => utcAt(10)->format('Y-m-d H:i:s'),
        'room_id' => $this->room->id,
    ]);
});

it('não conflita com o equipamento que ele próprio ocupa ao trocar de sala mantendo o horário', function (): void {
    $procedure = procedureWithPortableEquipment();

    $equipment = $procedure->equipment()->sole();

    $appointment = EquipmentReservations::reserve(bookedAt(10, overrides: [
        'procedure_id' => $procedure->id,
    ]), $equipment);

    $otherRoom = Room::factory()->create(['clinic_id' => $this->clinic->id]);

    putAppointment($appointment, [
        'procedure_id' => $procedure->id,
        'room_id' => $otherRoom->id,
    ])->assertOk();

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'room_id' => $otherRoom->id,
    ]);

    $this->assertDatabaseHas('appointment_equipment', [
        'appointment_id' => $appointment->id,
        'equipment_id' => $equipment->id,
    ]);
});

// ─── Antecedência mínima cobrada só quando o horário muda ────────────────────

it('edita agendamento que começa em menos de 1h quando o horário é reenviado intacto', function (): void {
    // Agora são 09:00 locais; o agendamento começa às 09:30 do mesmo dia.
    $startsAt = utcAt(9, 30, '2026-09-09');
    $appointment = bookedAt(9, overrides: [
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->copy()->addHour(),
    ]);

    $otherRoom = Room::factory()->create(['clinic_id' => $this->clinic->id]);

    putAppointment($appointment, ['room_id' => $otherRoom->id])
        ->assertOk()
        ->assertJsonPath('data.room.id', $otherRoom->id);

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'room_id' => $otherRoom->id,
        'starts_at' => $startsAt->format('Y-m-d H:i:s'),
    ]);
});

it('aceita o horário atual reenviado com offset explícito, equivalente ao instante gravado', function (): void {
    $startsAt = utcAt(9, 30, '2026-09-09');
    $appointment = bookedAt(9, overrides: [
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->copy()->addHour(),
    ]);

    $otherRoom = Room::factory()->create(['clinic_id' => $this->clinic->id]);

    // Mesmo instante, outra representação: 09:30-03:00 == 12:30 UTC.
    putAppointment($appointment, [
        'room_id' => $otherRoom->id,
        'starts_at' => '2026-09-09T09:30:00-03:00',
    ])->assertOk();

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'room_id' => $otherRoom->id,
        'starts_at' => $startsAt->format('Y-m-d H:i:s'),
    ]);
});

it('recusa remarcar para outro horário sem 1h de antecedência mesmo já estando próximo', function (): void {
    $startsAt = utcAt(9, 30, '2026-09-09');
    $appointment = bookedAt(9, overrides: [
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->copy()->addHour(),
    ]);

    $response = putAppointment($appointment, ['starts_at' => '2026-09-09T09:45:00'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('starts_at', 'details');

    expect($response->json('details.starts_at.0'))
        ->toBe('O agendamento deve ter no mínimo 1 hora de antecedência.');

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'starts_at' => $startsAt->format('Y-m-d H:i:s'),
    ]);
});

it('corrige a observação do agendamento no passado com o horário reenviado intacto', function (): void {
    $startsAt = utcAt(10, date: '2026-09-08');
    $appointment = bookedAt(10, overrides: [
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->copy()->addHour(),
    ]);

    putAppointment($appointment, [
        'starts_at' => clinicIso(10, date: '2026-09-08'),
        'notes' => 'Ajuste retroativo.',
    ])->assertOk();

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'notes' => 'Ajuste retroativo.',
        'starts_at' => $startsAt->format('Y-m-d H:i:s'),
    ]);
});

it('aceita apontar o agendamento passado para outro horário também passado', function (): void {
    $startsAt = utcAt(10, date: '2026-09-08');
    $appointment = bookedAt(10, overrides: [
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->copy()->addHour(),
    ]);

    // O atendimento começou uma hora mais tarde do que fora marcado, e a
    // recepção corrige o registro depois do fato. A antecedência mínima não se
    // aplica: ela protege o horário futuro, não o histórico.
    putAppointment($appointment, [
        'starts_at' => clinicIso(11, date: '2026-09-08'),
    ])->assertOk();

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'starts_at' => utcAt(11, date: '2026-09-08')->format('Y-m-d H:i:s'),
    ]);
});

it('mantém a janela de funcionamento valendo na correção retroativa', function (): void {
    $startsAt = utcAt(10, date: '2026-09-08');
    $appointment = bookedAt(10, overrides: [
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->copy()->addHour(),
    ]);

    // 05:00 local é antes da abertura: passado não significa sem regra.
    $response = putAppointment($appointment, [
        'starts_at' => clinicIso(5, date: '2026-09-08'),
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('starts_at', 'details');

    expect($response->json('details.starts_at.0'))->not->toBeNull();

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'starts_at' => $startsAt->format('Y-m-d H:i:s'),
    ]);
});

it('mantém o conflito de recursos valendo na correção retroativa', function (): void {
    $startsAt = utcAt(10, date: '2026-09-08');
    $appointment = bookedAt(10, overrides: [
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->copy()->addHour(),
    ]);

    // Outro agendamento ocupa o profissional às 14:00 local de ontem.
    $occupied = utcAt(14, date: '2026-09-08');
    bookedAt(14, overrides: [
        'client_id' => User::factory()->create(['clinic_id' => $this->clinic->id])->id,
        'starts_at' => $occupied,
        'ends_at' => $occupied->copy()->addHour(),
    ]);

    putAppointment($appointment, [
        'starts_at' => clinicIso(14, date: '2026-09-08'),
    ])->assertStatus(409);

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'starts_at' => $startsAt->format('Y-m-d H:i:s'),
    ]);
});

// ─── Validações de horário, compatibilidade e precedência ────────────────────

it('recusa payload inválido apontando o campo certo', function (string $case, string $field, string $fragment): void {
    $appointment = bookedAt(10);

    $overrides = match ($case) {
        // Agora são 09:00 locais de 09/09; 09:30 do mesmo dia tem menos de 1h
        // de antecedência (e ainda está dentro da janela de funcionamento).
        'antecedencia' => ['starts_at' => '2026-09-09T09:30:00'],
        'janela' => ['starts_at' => '2026-09-10T19:00:00'],
        'profissional-incompativel' => [
            'professional_id' => tap(User::factory()->create(['clinic_id' => $this->clinic->id]))->assignRole('professional')->id,
        ],
        'sala-incompativel' => (function (): array {
            $equipmentRoom = Room::factory()->create(['clinic_id' => $this->clinic->id]);
            $equipment = Equipment::factory()->create([
                'clinic_id' => $this->clinic->id,
                'room_id' => $equipmentRoom->id,
                'name' => 'Laser Fracionado',
            ]);
            $procedure = EquipmentReservations::require(Procedure::factory()->create([
                'clinic_id' => $this->clinic->id,
                'duration_minutes' => 60,
            ]), $equipment);
            $procedure->professionals()->attach(test()->professional->id);

            // Procedimento exige a sala do equipamento; enviamos outra.
            return ['procedure_id' => $procedure->id];
        })(),
        // Dois problemas no mesmo payload: o procedimento é avaliado primeiro.
        'procedimento-e-sala-inativos' => (function (): array {
            $procedure = Procedure::factory()->create([
                'clinic_id' => test()->clinic->id,
                'duration_minutes' => 60,
                'equipment_id' => null,
                'is_active' => false,
            ]);
            $procedure->professionals()->attach(test()->professional->id);

            return [
                'procedure_id' => $procedure->id,
                'room_id' => Room::factory()->inactive()->create(['clinic_id' => test()->clinic->id])->id,
            ];
        })(),
    };

    $response = putAppointment($appointment, [...$overrides, 'starts_at' => $overrides['starts_at'] ?? '2026-09-10T15:00:00'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors($field, 'details');

    expect($response->json("details.{$field}.0"))->toContain($fragment)
        ->and(array_keys($response->json('details')))->toBe([$field]);
})->with([
    'menos de 1h de antecedência' => ['antecedencia', 'starts_at', 'antecedência'],
    'fora do horário de funcionamento' => ['janela', 'starts_at', 'horário de funcionamento'],
    'profissional não realiza o procedimento' => ['profissional-incompativel', 'professional_id', 'não realiza este procedimento'],
    'sala não comporta o equipamento' => ['sala-incompativel', 'room_id', 'A sala selecionada não é compatível com o equipamento Laser Fracionado.'],
    'procedimento inativo tem precedência sobre sala inativa' => ['procedimento-e-sala-inativos', 'procedure_id', 'não encontrado ou inativo'],
]);

// ─── Profissional inativo ────────────────────────────────────────────────────

it('recusa trocar o profissional do agendamento por um inativo', function (): void {
    $inactive = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => false]);
    $inactive->assignRole('professional');
    $this->procedure->professionals()->attach($inactive->id);

    $appointment = bookedAt(10);

    putAppointment($appointment, ['professional_id' => $inactive->id])
        ->assertUnprocessable()
        ->assertJsonPath('details.professional_id', ['O profissional está inativo.']);

    expect($appointment->fresh()->professional_id)->toBe($this->professional->id);
});

it('aceita editar o agendamento mantendo o profissional que foi desativado', function (string $case, int $expectedHour): void {
    $appointment = bookedAt(10);
    $this->professional->update(['is_active' => false]);

    $overrides = match ($case) {
        'mesmo-horario' => ['notes' => 'Aguardando remarcação'],
        'remarcando' => ['starts_at' => '2026-09-10T15:00:00'],
        'uuid-maiusculo' => ['professional_id' => strtoupper($this->professional->id)],
    };

    putAppointment($appointment, $overrides)->assertOk();

    expect($appointment->fresh()->starts_at->eq(utcAt($expectedHour)))->toBeTrue();
})->with([
    'mesmo horário' => ['mesmo-horario', 10],
    'remarcando' => ['remarcando', 15],
    'uuid do profissional em maiúsculas' => ['uuid-maiusculo', 10],
]);

// ─── Autorização ─────────────────────────────────────────────────────────────

it('devolve 403 para papéis sem permissão de editar agendamento', function (string $role): void {
    $appointment = bookedAt(10);

    $user = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $user->assignRole($role);

    Passport::actingAs($user);

    $this->putJson("/api/v1/appointments/{$appointment->id}", [
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->procedure->id,
        'room_id' => $this->room->id,
        'starts_at' => '2026-09-10T15:00:00',
    ])->assertForbidden();
})->with(['professional', 'client']);

it('devolve 401 ao editar agendamento sem autenticação', function (): void {
    $appointment = bookedAt(10);

    $this->putJson("/api/v1/appointments/{$appointment->id}", [
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->procedure->id,
        'room_id' => $this->room->id,
        'starts_at' => '2026-09-10T15:00:00',
    ])->assertUnauthorized();
});

// ─── Regressão do trait compartilhado com a criação ──────────────────────────

it('mantém client_id obrigatório na criação depois do trait compartilhado', function (): void {
    Passport::actingAs($this->receptionist);

    $this->postJson('/api/v1/appointments', [
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->procedure->id,
        'room_id' => $this->room->id,
        'starts_at' => '2026-09-10T15:00:00',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('client_id', 'details');
});

function latestActivityProperties(Appointment $appointment): array
{
    $activity = Activity::query()
        ->where('subject_id', $appointment->id)
        ->latest('id')
        ->first();

    expect($activity)->not->toBeNull();

    return $activity->properties->toArray();
}

describe('trilha de auditoria da edição do agendamento', function (): void {
    it('registra procedimento e preço antigos e novos ao trocar o procedimento', function (): void {
        $appointment = bookedAt(10);

        $moreExpensiveProcedure = Procedure::factory()->create([
            'clinic_id' => $this->clinic->id,
            'duration_minutes' => 60,
            'price' => 350.00,
        ]);

        $moreExpensiveProcedure->professionals()->attach($this->professional->id);

        putAppointment($appointment, ['procedure_id' => $moreExpensiveProcedure->id])->assertOk();

        $properties = latestActivityProperties($appointment);

        expect($properties['old']['procedure_id'])->toBe($this->procedure->id)
            ->and($properties['attributes']['procedure_id'])->toBe($moreExpensiveProcedure->id)
            ->and((float) $properties['old']['price'])->toBe(200.00)
            ->and((float) $properties['attributes']['price'])->toBe(350.00);
    });

    it('registra a sala antiga e a nova ao trocar a sala', function (): void {
        $appointment = bookedAt(10);

        $otherRoom = Room::factory()->create(['clinic_id' => $this->clinic->id]);

        putAppointment($appointment, ['room_id' => $otherRoom->id])->assertOk();

        $properties = latestActivityProperties($appointment);

        expect($properties['old']['room_id'])->toBe($this->room->id)
            ->and($properties['attributes']['room_id'])->toBe($otherRoom->id);
    });

    it('mantém registrando status, horários, profissional e motivo de revisão no reagendamento', function (): void {
        $otherProfessional = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
        $otherProfessional->assignRole('professional');
        $this->procedure->professionals()->attach($otherProfessional->id);

        $appointment = bookedAt(10, 60, [
            'status' => AppointmentStatus::Confirmed,
            'review_reason' => 'Cliente pediu confirmação por telefone',
        ]);

        putAppointment($appointment, [
            'professional_id' => $otherProfessional->id,
            'starts_at' => '2026-09-10T15:00:00',
        ])->assertOk();

        $properties = latestActivityProperties($appointment);

        expect($properties['old']['status'])->toBe(AppointmentStatus::Confirmed->value)
            ->and($properties['attributes']['status'])->toBe(AppointmentStatus::Pending->value)
            ->and($properties['old']['professional_id'])->toBe($this->professional->id)
            ->and($properties['attributes']['professional_id'])->toBe($otherProfessional->id)
            ->and(Carbon::parse($properties['old']['starts_at'])->eq(utcAt(10)))->toBeTrue()
            ->and(Carbon::parse($properties['attributes']['starts_at'])->eq(utcAt(15)))->toBeTrue()
            ->and(Carbon::parse($properties['old']['ends_at'])->eq(utcAt(11)))->toBeTrue()
            ->and(Carbon::parse($properties['attributes']['ends_at'])->eq(utcAt(16)))->toBeTrue()
            ->and($properties['old']['review_reason'])->toBe('Cliente pediu confirmação por telefone')
            ->and($properties['attributes']['review_reason'])->toBeNull();
    });

    it('não registra nova entrada quando o PUT muda apenas campos fora da trilha', function (): void {
        $appointment = bookedAt(10);

        $entriesBefore = Activity::query()->where('subject_id', $appointment->id)->count();

        putAppointment($appointment, ['notes' => 'Paciente avisou que chegará mais cedo'])->assertOk();

        expect(Activity::query()->where('subject_id', $appointment->id)->count())->toBe($entriesBefore);
    });
});
