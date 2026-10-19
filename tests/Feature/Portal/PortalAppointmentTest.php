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
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\EquipmentReservations;
use Tests\Support\PortalFixtures;
use Tests\TestCase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    // 12:00 UTC = 09:00 em São Paulo, dentro da janela 08:00–18:00: os horários
    // relativos abaixo ficam determinísticos em vez de depender do relógio real.
    Carbon::setTestNow('2026-09-09 12:00:00');

    PortalFixtures::boot($this);
});

// ─── POST /api/v1/portal/appointments ────────────────────────────────────────

it('POST /api/v1/portal/appointments retorna 422 para conflito de horário', function (): void {
    $startsAt = Carbon::now()->addDays(2)->startOfHour();

    Appointment::factory()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->procedure->id,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->copy()->addMinutes(60),
        'status' => AppointmentStatus::Pending,
    ]);

    Passport::actingAs($this->client);

    $this->postJson('/api/v1/portal/appointments', [
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->procedure->id,
        'starts_at' => $startsAt->toIso8601String(),
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('starts_at', 'details');
});

it('POST /api/v1/portal/appointments retorna 422 quando o profissional é de outra clínica', function (): void {
    $otherClinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($otherClinic->id);

    $foreignProfessional = User::factory()->create([
        'clinic_id' => $otherClinic->id,
        'is_active' => true,
    ]);
    $foreignProfessional->assignRole('professional');

    Passport::actingAs($this->client);

    $response = $this->postJson('/api/v1/portal/appointments', [
        'professional_id' => $foreignProfessional->id,
        'procedure_id' => $this->procedure->id,
        'starts_at' => Carbon::now()->addDays(2)->toIso8601String(),
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('professional_id', 'details');

    // O motivo precisa ser o tenant, e não qualquer outra recusa que caia no
    // mesmo campo.
    expect($response->json('details.professional_id'))
        ->toContain('O registro informado não pertence à sua clínica.');

    $this->assertDatabaseCount('appointments', 0);
});

it('POST /api/v1/portal/appointments retorna 422 quando o profissional habilitado está inativo', function (): void {
    $this->professional->forceFill(['is_active' => false])->save();

    Passport::actingAs($this->client);

    $this->postJson('/api/v1/portal/appointments', [
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->procedure->id,
        'starts_at' => Carbon::now()->addDays(2)->toIso8601String(),
    ])->assertUnprocessable()
        ->assertJsonPath('details.professional_id', ['O profissional está inativo.']);

    $this->assertDatabaseCount('appointments', 0);
});

it('POST /api/v1/portal/appointments retorna 422 quando o profissional informado é um cliente da própria clínica', function (): void {
    $anotherClient = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'is_active' => true,
    ]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    $anotherClient->assignRole('client');

    Passport::actingAs($this->client);

    $response = $this->postJson('/api/v1/portal/appointments', [
        'professional_id' => $anotherClient->id,
        'procedure_id' => $this->procedure->id,
        'starts_at' => Carbon::now()->addDays(2)->toIso8601String(),
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('professional_id', 'details');

    expect($response->json('details.professional_id'))
        ->toContain('O usuário informado não possui o papel necessário nesta clínica.');
});

it('POST /api/v1/portal/appointments retorna 422 quando o profissional informado é da equipe administrativa da própria clínica', function (string $role): void {
    $staff = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'is_active' => true,
    ]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    $staff->assignRole($role);
    PortalFixtures::enableProfessional($this->procedure, $staff);

    Passport::actingAs($this->client);

    $response = $this->postJson('/api/v1/portal/appointments', [
        'professional_id' => $staff->id,
        'procedure_id' => $this->procedure->id,
        'starts_at' => Carbon::now()->addDays(2)->toIso8601String(),
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('professional_id', 'details');

    expect($response->json('details.professional_id'))
        ->toContain('O usuário informado não possui o papel necessário nesta clínica.');
})->with(['receptionist']);

it('POST /api/v1/portal/appointments recusa profissional que não realiza o procedimento escolhido', function (): void {
    // Profissional legítimo da clínica, mas sem vínculo com o procedimento: o
    // portal precisa recusar exatamente como a recepção recusa.
    $outsider = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'is_active' => true,
    ]);
    $outsider->assignRole('professional');

    Passport::actingAs($this->client);

    $response = $this->postJson('/api/v1/portal/appointments', [
        'professional_id' => $outsider->id,
        'procedure_id' => $this->procedure->id,
        'starts_at' => Carbon::now()->addDays(2)->toIso8601String(),
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('professional_id', 'details');

    expect($response->json('details.professional_id'))
        ->toBe(['O profissional selecionado não realiza este procedimento.']);

    $this->assertDatabaseCount('appointments', 0);
});

it('POST /api/v1/portal/appointments aceita profissional com papel owner', function (): void {
    $owner = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'is_active' => true,
    ]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    $owner->assignRole('owner');

    PortalFixtures::enableProfessional($this->procedure, $owner);

    Passport::actingAs($this->client);

    $this->postJson('/api/v1/portal/appointments', [
        'professional_id' => $owner->id,
        'procedure_id' => $this->procedure->id,
        'starts_at' => Carbon::now()->addDays(2)->toIso8601String(),
    ])->assertCreated();

    $this->assertDatabaseHas('appointments', [
        'client_id' => $this->client->id,
        'professional_id' => $owner->id,
    ]);
});

it('POST /api/v1/portal/appointments retorna 422 quando o procedimento é de outra clínica', function (): void {
    $otherClinic = Clinic::factory()->create();

    $foreignProcedure = Procedure::factory()->create([
        'clinic_id' => $otherClinic->id,
        'duration_minutes' => 60,
        'available_online' => true,
    ]);

    Passport::actingAs($this->client);

    $this->postJson('/api/v1/portal/appointments', [
        'professional_id' => $this->professional->id,
        'procedure_id' => $foreignProcedure->id,
        'starts_at' => Carbon::now()->addDays(2)->toIso8601String(),
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('procedure_id', 'details');
});

// ─── PATCH /api/v1/portal/appointments/{id}/cancel ───────────────────────────

it('PATCH /api/v1/portal/appointments/{id}/cancel cancela agendamento com mais de 24h de antecedência', function (): void {
    $startsAt = Carbon::now()->addDays(3);

    $appointment = Appointment::factory()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->procedure->id,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->copy()->addHour(),
        'status' => AppointmentStatus::Pending,
    ]);

    Passport::actingAs($this->client);

    $this->patchJson("/api/v1/portal/appointments/{$appointment->id}/cancel")
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');
});

it('PATCH /api/v1/portal/appointments/{id}/cancel recusa pelo status, não pela antecedência, o atendimento em andamento', function (): void {
    $startsAt = Carbon::now()->addHours(2);

    $appointment = Appointment::factory()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->procedure->id,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->copy()->addHour(),
        'status' => AppointmentStatus::InProgress,
    ]);

    Passport::actingAs($this->client);

    $response = $this->patchJson("/api/v1/portal/appointments/{$appointment->id}/cancel")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('status', 'details')
        ->assertJsonMissingPath('details.starts_at');

    expect($response->json('details.status.0'))
        ->toBe('Apenas agendamentos pendentes ou confirmados podem ser cancelados.');

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'status' => AppointmentStatus::InProgress->value,
        'cancelled_at' => null,
    ]);
});

it('PATCH /api/v1/portal/appointments/{id}/cancel retorna 422 com menos de 24h de antecedência', function (): void {
    $startsAt = Carbon::now()->addHours(12);

    $appointment = Appointment::factory()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->procedure->id,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->copy()->addHour(),
        'status' => AppointmentStatus::Pending,
    ]);

    Passport::actingAs($this->client);

    $this->patchJson("/api/v1/portal/appointments/{$appointment->id}/cancel")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('starts_at', 'details');
});

// ─── Recorte do agendamento entregue ao paciente ─────────────────────────────

/**
 * Colunas internas do agendamento que o paciente nunca pode receber: elas
 * pertencem à operação da clínica, não a quem marcou o horário.
 */
const PORTAL_INTERNAL_FIELDS = [
    'clinic_id',
    'client_id',
    'professional_id',
    'procedure_id',
    'room_id',
    'equipment_ids',
    'notes',
    'review_reason',
    'cancelled_at',
    'created_at',
    'updated_at',
];

/**
 * Agendamento do cliente autenticado com todas as colunas internas preenchidas,
 * para que um vazamento apareça como valor de verdade e não como nulo.
 */
function portalAppointmentWithInternalData(AppointmentStatus $status = AppointmentStatus::Pending): Appointment
{
    /** @var TestCase $test */
    $test = test();

    $startsAt = Carbon::now()->addDays(3);

    return EquipmentReservations::reserve(Appointment::factory()->create([
        'clinic_id' => $test->clinic->id,
        'client_id' => $test->client->id,
        'professional_id' => $test->professional->id,
        'procedure_id' => $test->procedure->id,
        'room_id' => Room::factory()->create(['clinic_id' => $test->clinic->id])->id,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->copy()->addHour(),
        'status' => $status,
        'notes' => 'Anotação interna da recepção.',
        'review_reason' => 'Motivo interno de revisão.',
    ]), Equipment::factory()->create(['clinic_id' => $test->clinic->id]));
}

/** Aponta a coluna interna que escapou, em vez de só acusar contagem de chaves. */
function assertNoInternalFields(TestResponse $response, string $prefix): void
{
    foreach (PORTAL_INTERNAL_FIELDS as $field) {
        $response->assertJsonMissingPath("{$prefix}.{$field}");
    }
}

it('GET /api/v1/portal/appointments entrega só os campos do contrato do paciente', function (): void {
    $appointment = portalAppointmentWithInternalData();

    Passport::actingAs($this->client);

    $response = $this->getJson('/api/v1/portal/appointments')->assertOk();

    assertNoInternalFields($response, 'data.data.0');

    expect(array_keys($response->json('data.data.0')))
        ->toEqualCanonicalizing(['id', 'status', 'starts_at', 'ends_at', 'price', 'procedure', 'professional'])
        ->and($response->json('data.data.0.id'))->toBe($appointment->id)
        ->and($response->json('data.data.0.starts_at'))->toBe($appointment->starts_at->toISOString())
        ->and($response->json('data.data.0.ends_at'))->toBe($appointment->ends_at->toISOString());
});

it('GET /api/v1/portal/appointments recorta também o procedimento e o profissional embutidos', function (): void {
    portalAppointmentWithInternalData();

    Passport::actingAs($this->client);

    $response = $this->getJson('/api/v1/portal/appointments')->assertOk();

    expect(array_keys($response->json('data.data.0.procedure')))
        ->toEqualCanonicalizing(['id', 'name', 'duration_minutes'])
        ->and($response->json('data.data.0.procedure.name'))->toBe($this->procedure->name)
        ->and($response->json('data.data.0.procedure.duration_minutes'))->toBe($this->procedure->duration_minutes)
        ->and(array_keys($response->json('data.data.0.professional')))
        ->toEqualCanonicalizing(['id', 'name'])
        ->and($response->json('data.data.0.professional.name'))->toBe($this->professional->name);
});

it('POST /api/v1/portal/appointments cria o agendamento pendente do cliente e entrega só os campos do contrato do paciente', function (): void {
    Passport::actingAs($this->client);

    $response = $this->postJson('/api/v1/portal/appointments', [
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->procedure->id,
        'starts_at' => Carbon::now()->addDays(2)->toIso8601String(),
    ])->assertCreated();

    assertNoInternalFields($response, 'data');

    expect(array_keys($response->json('data')))
        ->toEqualCanonicalizing(['id', 'status', 'starts_at', 'ends_at', 'price', 'procedure', 'professional'])
        ->and($response->json('data.procedure.id'))->toBe($this->procedure->id)
        ->and($response->json('data.professional.id'))->toBe($this->professional->id);

    $this->assertDatabaseHas('appointments', [
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
        'status' => 'pending',
    ]);
});

it('PATCH /api/v1/portal/appointments/{id}/cancel cancela o agendamento confirmado pela clínica e entrega só os campos do contrato do paciente, sem as relações não carregadas', function (): void {
    $appointment = portalAppointmentWithInternalData(AppointmentStatus::Confirmed);

    Passport::actingAs($this->client);

    $response = $this->patchJson("/api/v1/portal/appointments/{$appointment->id}/cancel")
        ->assertOk()
        ->assertJsonPath('data.id', $appointment->id)
        ->assertJsonPath('data.status', 'cancelled')
        ->assertJsonMissingPath('data.procedure')
        ->assertJsonMissingPath('data.professional');

    assertNoInternalFields($response, 'data');

    expect(array_keys($response->json('data')))
        ->toEqualCanonicalizing(['id', 'status', 'starts_at', 'ends_at', 'price'])
        ->and($response->json('data.price'))->not->toBeNull();

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'status' => AppointmentStatus::Cancelled->value,
    ]);
});
