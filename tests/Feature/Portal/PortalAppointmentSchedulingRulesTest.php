<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

uses(RefreshDatabase::class);

/**
 * Contexto mínimo do portal: clínica com a janela informada, cliente
 * autenticável, profissional e procedimento de 60 min disponível online.
 *
 * @param  array<string, mixed>  $clinicAttrs
 */
function bootPortalWindowClinic(array $clinicAttrs = [], int $durationMinutes = 60)
{
    /** @var TestCase $test */
    $test = test();

    $test->clinic = Clinic::factory()->create($clinicAttrs);

    app(PermissionRegistrar::class)->setPermissionsTeamId($test->clinic->id);

    $test->client = User::factory()->create(['clinic_id' => $test->clinic->id, 'is_active' => true]);
    $test->client->assignRole('client');

    $test->professional = User::factory()->create(['clinic_id' => $test->clinic->id, 'is_active' => true]);
    $test->professional->assignRole('professional');

    $test->procedure = Procedure::factory()->create([
        'clinic_id' => $test->clinic->id,
        'duration_minutes' => $durationMinutes,
        'equipment_id' => null,
        'available_online' => true,
    ]);

    return $test;
}

/**
 * Dispara o POST do portal com o horário informado, autenticado como cliente.
 */
function postPortalAppointmentAt(string $startsAt, ?string $procedureId = null): TestResponse
{
    /** @var TestCase $test */
    $test = test();

    Passport::actingAs($test->client);

    return $test->postJson('/api/v1/portal/appointments', [
        'professional_id' => $test->professional->id,
        'procedure_id' => $procedureId ?? $test->procedure->id,
        'starts_at' => $startsAt,
    ]);
}

/**
 * Relógio de parede realmente gravado na coluna `timestamp` (sem fuso), lido
 * cru do banco — o JSON da resposta não prova como o valor foi persistido.
 */
function storedPortalStartsAt(): string
{
    return Carbon::parse(DB::table('appointments')->value('starts_at'))->format('Y-m-d H:i:s');
}

/**
 * @return list<string> mensagens de erro do campo informado
 */
function portalErrorsFor(TestResponse $response, string $field): array
{
    return $response->json("details.{$field}") ?? [];
}

// ─── Janela de funcionamento no POST /portal/appointments ────────────────────

it('recusa no portal 19:00 sem offset por estar depois do fechamento da clínica', function (): void {
    Carbon::setTestNow('2026-09-09 12:00:00');

    bootPortalWindowClinic();

    $response = postPortalAppointmentAt('2026-09-10T19:00:00')
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('starts_at', 'details');

    expect(portalErrorsFor($response, 'starts_at')[0])
        ->toContain('horário de funcionamento')
        ->toContain('08:00')
        ->toContain('18:00');

    $this->assertDatabaseCount('appointments', 0);
});

it('cria pelo portal o agendamento das 08:00 sem offset e persiste o instante em UTC', function (): void {
    Carbon::setTestNow('2026-09-09 12:00:00');

    bootPortalWindowClinic();

    postPortalAppointmentAt('2026-09-10T08:00:00')->assertCreated();

    // 08:00 local em São Paulo (-03:00) = 11:00 UTC na coluna sem fuso.
    expect(storedPortalStartsAt())->toBe('2026-09-10 11:00:00');
});

it('aceita pelo portal horário local ainda por vir hoje, mesmo já passado no relógio UTC', function (): void {
    // 15:20 UTC = 12:20 em São Paulo; o pedido é para 14:30 local, que já passou
    // se lido como UTC mas ainda está por vir no relógio da clínica.
    Carbon::setTestNow('2026-09-10 15:20:00');

    bootPortalWindowClinic();

    postPortalAppointmentAt('2026-09-10T14:30:00')->assertCreated();

    expect(storedPortalStartsAt())->toBe('2026-09-10 17:30:00');
});

it('recusa no portal horário local já passado em clínica de fuso positivo', function (): void {
    // 02:00 UTC = 11:00 em Tóquio; o pedido é para 10:00 local, uma hora atrás.
    Carbon::setTestNow('2026-09-10 02:00:00');

    bootPortalWindowClinic(['timezone' => 'Asia/Tokyo']);

    $response = postPortalAppointmentAt('2026-09-10T10:00:00')
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('starts_at', 'details');

    expect(portalErrorsFor($response, 'starts_at')[0])
        ->toBe('O agendamento deve ter no mínimo 1 hora de antecedência.');

    $this->assertDatabaseCount('appointments', 0);
});

it('recusa no portal horário passado com a mensagem de antecedência, não a da janela', function (): void {
    // 15:00 UTC = 12:00 em São Paulo; 10:00 local está no passado e dentro da janela.
    Carbon::setTestNow('2026-09-10 15:00:00');

    bootPortalWindowClinic();

    $response = postPortalAppointmentAt('2026-09-10T10:00:00')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('starts_at', 'details');

    expect(portalErrorsFor($response, 'starts_at')[0])
        ->toBe('O agendamento deve ter no mínimo 1 hora de antecedência.');

    $this->assertDatabaseCount('appointments', 0);
});

// ─── Antecedência mínima no portal ───────────────────────────────────────────

it('recusa no portal horário 30 min à frente ainda que dentro da janela', function (): void {
    // 15:00 UTC = 12:00 em São Paulo; 12:30 local está no futuro e dentro da
    // janela, mas sem a antecedência mínima.
    Carbon::setTestNow('2026-09-10 15:00:00');

    bootPortalWindowClinic();

    $response = postPortalAppointmentAt('2026-09-10T12:30:00')
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('starts_at', 'details');

    expect(portalErrorsFor($response, 'starts_at')[0])
        ->toBe('O agendamento deve ter no mínimo 1 hora de antecedência.');

    $this->assertDatabaseCount('appointments', 0);
});

it('cria pelo portal o agendamento pouco mais de 1h à frente dentro da janela', function (): void {
    // 15:00 UTC = 12:00 em São Paulo; 13:05 local está 1h05 à frente.
    Carbon::setTestNow('2026-09-10 15:00:00');

    bootPortalWindowClinic();

    postPortalAppointmentAt('2026-09-10T13:05:00')->assertCreated();

    expect(storedPortalStartsAt())->toBe('2026-09-10 16:05:00');
});

// ─── Procedimento indisponível ───────────────────────────────────────────────

it('recusa no portal agendamento de procedimento inativo', function (): void {
    Carbon::setTestNow('2026-09-09 12:00:00');

    $test = bootPortalWindowClinic();

    $inactive = Procedure::factory()->create([
        'clinic_id' => $test->clinic->id,
        'duration_minutes' => 60,
        'equipment_id' => null,
        'available_online' => true,
        'is_active' => false,
    ]);

    $response = postPortalAppointmentAt('2026-09-10T09:00:00', $inactive->id)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('procedure_id', 'details');

    expect(portalErrorsFor($response, 'procedure_id')[0])
        ->toBe('Procedimento não encontrado ou inativo.');

    $this->assertDatabaseCount('appointments', 0);
});

it('recusa no portal agendamento de procedimento removido', function (): void {
    Carbon::setTestNow('2026-09-09 12:00:00');

    $test = bootPortalWindowClinic();

    $deleted = Procedure::factory()->create([
        'clinic_id' => $test->clinic->id,
        'duration_minutes' => 60,
        'equipment_id' => null,
        'available_online' => true,
    ]);
    $deleted->delete();

    postPortalAppointmentAt('2026-09-10T09:00:00', $deleted->id)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('procedure_id', 'details');

    $this->assertDatabaseCount('appointments', 0);
});

// ─── Ownership no cancelamento ───────────────────────────────────────────────

it('não cancela pelo portal agendamento de outro cliente e mantém o registro intacto', function (): void {
    Carbon::setTestNow('2026-09-09 12:00:00');

    $test = bootPortalWindowClinic();

    $otherClient = User::factory()->create(['clinic_id' => $test->clinic->id, 'is_active' => true]);
    $otherClient->assignRole('client');

    $startsAt = Carbon::now()->addDays(3);

    $appointment = Appointment::factory()->create([
        'clinic_id' => $test->clinic->id,
        'client_id' => $otherClient->id,
        'professional_id' => $test->professional->id,
        'procedure_id' => $test->procedure->id,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->copy()->addHour(),
        'status' => AppointmentStatus::Pending,
    ]);

    Passport::actingAs($test->client);

    $this->patchJson("/api/v1/portal/appointments/{$appointment->id}/cancel")
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');

    $this->assertDatabaseHas('appointments', [
        'id' => $appointment->id,
        'status' => 'pending',
        'cancelled_at' => null,
    ]);
});
