<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\Room;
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
 * Contexto mínimo para o POST /appointments: clínica com a janela informada,
 * recepcionista autenticável, cliente, profissional habilitado, sala ativa e
 * procedimento de 60 min sem equipamento.
 *
 * @param  array<string, mixed>  $clinicAttrs
 */
function bootWindowClinic(array $clinicAttrs = [], int $durationMinutes = 60)
{
    /** @var TestCase $test */
    $test = test();

    $test->clinic = Clinic::factory()->create($clinicAttrs);

    app(PermissionRegistrar::class)->setPermissionsTeamId($test->clinic->id);

    $test->receptionist = User::factory()->create(['clinic_id' => $test->clinic->id, 'is_active' => true]);
    $test->receptionist->assignRole('receptionist');

    $test->client = User::factory()->create(['clinic_id' => $test->clinic->id, 'is_active' => true]);
    $test->professional = User::factory()->create(['clinic_id' => $test->clinic->id, 'is_active' => true]);
    $test->professional->assignRole('professional');

    $test->room = Room::factory()->create(['clinic_id' => $test->clinic->id]);

    $test->procedure = Procedure::factory()->create([
        'clinic_id' => $test->clinic->id,
        'duration_minutes' => $durationMinutes,
        'equipment_id' => null,
    ]);

    $test->procedure->professionals()->attach($test->professional->id);

    return $test;
}

/**
 * Dispara o POST /appointments com o horário informado, autenticado como
 * recepcionista da clínica montada.
 */
function postAppointmentAt(string $startsAt): TestResponse
{
    /** @var TestCase $test */
    $test = test();

    Passport::actingAs($test->receptionist);

    return $test->postJson('/api/v1/appointments', [
        'client_id' => $test->client->id,
        'professional_id' => $test->professional->id,
        'procedure_id' => $test->procedure->id,
        'room_id' => $test->room->id,
        'starts_at' => $startsAt,
    ]);
}

/**
 * Relógio de parede realmente gravado na coluna `timestamp` (sem fuso), lido
 * cru do banco — o JSON da resposta não prova como o valor foi persistido.
 */
function storedStartsAt(): string
{
    return Carbon::parse(DB::table('appointments')->value('starts_at'))->format('Y-m-d H:i:s');
}

/**
 * @return list<string> mensagens de erro do campo `starts_at`
 */
function startsAtErrors(TestResponse $response): array
{
    return $response->json('details.starts_at') ?? [];
}

// ─── Janela de funcionamento no POST /appointments ───────────────────────────

it('cria o agendamento para 08:00 sem offset e persiste o instante em UTC', function (): void {
    Carbon::setTestNow('2026-09-09 12:00:00');

    bootWindowClinic();

    postAppointmentAt('2026-09-10T08:00:00')->assertCreated();

    // 08:00 local em São Paulo (-03:00) = 11:00 UTC na coluna sem fuso.
    expect(storedStartsAt())->toBe('2026-09-10 11:00:00');
});

it('recusa 19:00 sem offset por estar depois do fechamento', function (): void {
    Carbon::setTestNow('2026-09-09 12:00:00');

    bootWindowClinic();

    $response = postAppointmentAt('2026-09-10T19:00:00')
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('starts_at', 'details');

    expect(startsAtErrors($response)[0])
        ->toContain('horário de funcionamento')
        ->toContain('08:00')
        ->toContain('18:00');

    $this->assertDatabaseCount('appointments', 0);
});

it('recusa 07:30 sem offset por estar antes da abertura', function (): void {
    Carbon::setTestNow('2026-09-09 12:00:00');

    bootWindowClinic();

    $response = postAppointmentAt('2026-09-10T07:30:00')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('starts_at', 'details');

    expect(startsAtErrors($response)[0])->toContain('horário de funcionamento');

    $this->assertDatabaseCount('appointments', 0);
});

it('recusa 17:30 quando o procedimento de 60 min termina depois do fechamento', function (): void {
    Carbon::setTestNow('2026-09-09 12:00:00');

    bootWindowClinic();

    // Início dentro da janela, término 18:30 — quem barra é o fim do atendimento.
    $response = postAppointmentAt('2026-09-10T17:30:00')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('starts_at', 'details');

    expect(startsAtErrors($response)[0])->toContain('horário de funcionamento');

    $this->assertDatabaseCount('appointments', 0);
});

it('aceita horário sem offset daqui a 2h dentro do expediente local', function (): void {
    // 12:00 UTC = 09:00 em São Paulo; o pedido é para 11:00 local (2h à frente).
    Carbon::setTestNow('2026-09-10 12:00:00');

    bootWindowClinic();

    postAppointmentAt('2026-09-10T11:00:00')->assertCreated();

    expect(storedStartsAt())->toBe('2026-09-10 14:00:00');
});

it('aceita horário com offset explícito -03:00 e grava o mesmo instante do formato sem offset', function (): void {
    Carbon::setTestNow('2026-09-09 12:00:00');

    bootWindowClinic();

    postAppointmentAt('2026-09-10T08:00:00-03:00')->assertCreated();

    expect(storedStartsAt())->toBe('2026-09-10 11:00:00');
});

it('recusa 08:00 em UTC explícito porque equivale a 05:00 na clínica', function (): void {
    Carbon::setTestNow('2026-09-09 12:00:00');

    bootWindowClinic();

    $response = postAppointmentAt('2026-09-10T08:00:00Z')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('starts_at', 'details');

    expect(startsAtErrors($response)[0])->toContain('horário de funcionamento');

    $this->assertDatabaseCount('appointments', 0);
});

it('recusa horário no passado pela antecedência mínima', function (): void {
    Carbon::setTestNow('2026-09-10 12:00:00');

    bootWindowClinic();

    $response = postAppointmentAt('2026-09-09T10:00:00')
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('starts_at', 'details');

    expect(startsAtErrors($response)[0])->toContain('antecedência');

    $this->assertDatabaseCount('appointments', 0);
});

// ─── Janela e fuso customizados (America/Manaus, 07:00–12:00) ────────────────

it('aceita a abertura 07:00 da clínica em America/Manaus', function (): void {
    Carbon::setTestNow('2026-09-09 12:00:00');

    bootWindowClinic(['timezone' => 'America/Manaus', 'opening_time' => '07:00', 'closing_time' => '12:00']);

    postAppointmentAt('2026-09-10T07:00:00')->assertCreated();

    // 07:00 em Manaus (-04:00) = 11:00 UTC.
    expect(storedStartsAt())->toBe('2026-09-10 11:00:00');
});

it('recusa 12:30 na clínica em America/Manaus que fecha às 12:00', function (): void {
    Carbon::setTestNow('2026-09-09 12:00:00');

    bootWindowClinic(['timezone' => 'America/Manaus', 'opening_time' => '07:00', 'closing_time' => '12:00']);

    $response = postAppointmentAt('2026-09-10T12:30:00')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('starts_at', 'details');

    expect(startsAtErrors($response)[0])
        ->toContain('horário de funcionamento')
        ->toContain('07:00')
        ->toContain('12:00');

    $this->assertDatabaseCount('appointments', 0);
});

// ─── Dupla reserva do mesmo instante em grafias diferentes ───────────────────

it('recusa com 409 a segunda reserva do mesmo instante escrito em outro fuso', function (): void {
    Carbon::setTestNow('2026-09-09 12:00:00');

    bootWindowClinic();

    postAppointmentAt('2026-09-10T08:00:00')->assertCreated();

    // Mesmo instante, grafia em UTC: precisa colidir com a reserva anterior.
    postAppointmentAt('2026-09-10T11:00:00Z')
        ->assertStatus(409)
        ->assertJsonPath('code', 'RESOURCE_CONFLICT');

    $this->assertDatabaseCount('appointments', 1);
});
