<?php

declare(strict_types=1);

use App\Enums\Weekday;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\Room;
use App\Models\User;
use App\Services\Appointment\AppointmentTimeRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Pest\Support\HigherOrderTapProxy;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PortalFixtures;
use Tests\TestCase;

uses(RefreshDatabase::class);

/**
 * A janela válida do agendamento vem da grade semanal da clínica: cada dia da
 * semana tem a sua, e há dias em que a clínica simplesmente não atende. Vale
 * igual para a recepção (POST /appointments) e para o portal do cliente.
 */

/** Fecha os dias informados na grade da clínica. */
function closeWeekdays(Clinic $clinic, Weekday ...$weekdays): void
{
    $clinic->businessHours()
        ->whereIn('weekday', array_map(fn (Weekday $day): int => $day->value, $weekdays))
        ->update(['is_open' => false, 'opening_time' => null, 'closing_time' => null]);
}

/** Define a janela de um dia atendido da grade. */
function openWeekday(Clinic $clinic, Weekday $weekday, string $openingTime, string $closingTime): void
{
    $clinic->businessHours()
        ->where('weekday', $weekday->value)
        ->update(['is_open' => true, 'opening_time' => $openingTime, 'closing_time' => $closingTime]);
}

/**
 * Contexto mínimo do POST /appointments da recepção: clínica, recepcionista,
 * cliente, profissional habilitado, sala ativa e procedimento sem equipamento.
 *
 * @param  array<string, mixed>  $clinicAttrs
 */
function bootScheduleClinic(array $clinicAttrs = [], int $durationMinutes = 60): TestCase|HigherOrderTapProxy
{
    /** @var TestCase $test */
    $test = test();

    $test->clinic = Clinic::factory()->create($clinicAttrs);

    app(PermissionRegistrar::class)->setPermissionsTeamId($test->clinic->id);

    $test->receptionist = User::factory()->create(['clinic_id' => $test->clinic->id, 'is_active' => true]);
    $test->receptionist->assignRole('receptionist');

    $test->client = User::factory()->create(['clinic_id' => $test->clinic->id, 'is_active' => true]);
    $test->professional = User::factory()->create(['clinic_id' => $test->clinic->id, 'is_active' => true]);

    $test->room = Room::factory()->create(['clinic_id' => $test->clinic->id]);

    $test->procedure = Procedure::factory()->create([
        'clinic_id' => $test->clinic->id,
        'duration_minutes' => $durationMinutes,
        'equipment_id' => null,
    ]);

    $test->procedure->professionals()->attach($test->professional->id);

    return $test;
}

/** POST /appointments no horário informado, como recepcionista da clínica. */
function postScheduledAppointmentAt(string $startsAt): TestResponse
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

/** POST /portal/appointments no horário informado, como cliente. */
function postPortalScheduledAppointmentAt(string $startsAt): TestResponse
{
    /** @var TestCase $test */
    $test = test();

    Passport::actingAs($test->client);

    return $test->postJson('/api/v1/portal/appointments', [
        'professional_id' => $test->professional->id,
        'procedure_id' => $test->procedure->id,
        'starts_at' => $startsAt,
    ]);
}

/** @return list<string> mensagens de erro do campo `starts_at` */
function scheduleErrors(TestResponse $response): array
{
    return $response->json('details.starts_at') ?? [];
}

/**
 * Relógio de parede gravado na coluna `timestamp` (sem fuso), lido cru do banco
 * — é o que prova em que instante UTC o pedido caiu.
 */
function storedScheduleStartsAt(): string
{
    return Carbon::parse(DB::table('appointments')->value('starts_at'))->format('Y-m-d H:i:s');
}

// ─── Dia não atendido ────────────────────────────────────────────────────────

it('recusa na recepção o agendamento em dia fechado apontando a próxima data atendida', function (): void {
    Carbon::setTestNow('2026-08-07 12:00:00');

    $test = bootScheduleClinic();
    closeWeekdays($test->clinic, Weekday::Sunday);

    // 2026-08-09 é domingo; a segunda seguinte é 2026-08-10.
    $response = postScheduledAppointmentAt('2026-08-09T09:00:00')
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('starts_at', 'details');

    expect(scheduleErrors($response)[0])
        ->toBe('A clínica não atende neste dia. A próxima data em que a clínica atende é 10/08/2026.')
        ->not->toContain('horário de funcionamento');

    $this->assertDatabaseCount('appointments', 0);
});

it('recusa no portal o agendamento em dia fechado apontando a próxima data atendida', function (): void {
    Carbon::setTestNow('2026-08-07 12:00:00');

    PortalFixtures::boot($this);
    closeWeekdays($this->clinic, Weekday::Sunday);

    $response = postPortalScheduledAppointmentAt('2026-08-09T09:00:00')
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('starts_at', 'details');

    expect(scheduleErrors($response)[0])
        ->toBe('A clínica não atende neste dia. A próxima data em que a clínica atende é 10/08/2026.')
        ->not->toContain('horário de funcionamento');

    $this->assertDatabaseCount('appointments', 0);
});

it('aponta a segunda como próxima data quando o fim de semana inteiro está fechado', function (): void {
    Carbon::setTestNow('2026-08-07 12:00:00');

    $test = bootScheduleClinic();
    closeWeekdays($test->clinic, Weekday::Saturday, Weekday::Sunday);

    // Pedido no sábado 2026-08-08: o próximo dia atendido não é o dia seguinte.
    $response = postScheduledAppointmentAt('2026-08-08T09:00:00')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('starts_at', 'details');

    expect(scheduleErrors($response)[0])
        ->toBe('A clínica não atende neste dia. A próxima data em que a clínica atende é 10/08/2026.');

    $this->assertDatabaseCount('appointments', 0);
});

it('recusa sem prometer próxima data quando a clínica não atende em nenhum dia', function (): void {
    Carbon::setTestNow('2026-08-07 12:00:00');

    $test = bootScheduleClinic();
    closeWeekdays($test->clinic, ...Weekday::cases());

    $response = postScheduledAppointmentAt('2026-08-10T09:00:00')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('starts_at', 'details');

    expect(scheduleErrors($response)[0])->toBe('A clínica não atende neste dia.');

    $this->assertDatabaseCount('appointments', 0);
});

// ─── Janela própria do dia atendido ──────────────────────────────────────────

it('aceita e recusa na recepção conforme a janela reduzida do sábado', function (): void {
    Carbon::setTestNow('2026-08-07 12:00:00');

    $test = bootScheduleClinic();
    // Dias úteis seguem 08:00–18:00 (padrão da clínica); sábado atende meio período.
    openWeekday($test->clinic, Weekday::Saturday, '08:00', '12:00');

    postScheduledAppointmentAt('2026-08-08T09:00:00')->assertCreated();

    // 11:30 começa dentro, mas o atendimento de 60 min atravessaria o fechamento.
    $crossing = postScheduledAppointmentAt('2026-08-08T11:30:00')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('starts_at', 'details');

    expect(scheduleErrors($crossing)[0])
        ->toBe('O atendimento precisa ocorrer dentro do horário de funcionamento da clínica (08:00 às 12:00).');

    // 14:00 estaria dentro da janela dos dias úteis, mas não da do sábado.
    $afterClosing = postScheduledAppointmentAt('2026-08-08T14:00:00')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('starts_at', 'details');

    expect(scheduleErrors($afterClosing)[0])
        ->toBe('O atendimento precisa ocorrer dentro do horário de funcionamento da clínica (08:00 às 12:00).');

    $this->assertDatabaseCount('appointments', 1);
});

it('aceita e recusa no portal conforme a janela reduzida do sábado', function (): void {
    Carbon::setTestNow('2026-08-07 12:00:00');

    PortalFixtures::boot($this);
    openWeekday($this->clinic, Weekday::Saturday, '08:00', '12:00');

    postPortalScheduledAppointmentAt('2026-08-08T09:00:00')->assertCreated();

    $afterClosing = postPortalScheduledAppointmentAt('2026-08-08T14:00:00')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('starts_at', 'details');

    expect(scheduleErrors($afterClosing)[0])
        ->toBe('O atendimento precisa ocorrer dentro do horário de funcionamento da clínica (08:00 às 12:00).');

    $this->assertDatabaseCount('appointments', 1);
});

it('mantém a janela dos dias úteis para a segunda quando só o sábado foi reduzido', function (): void {
    Carbon::setTestNow('2026-08-07 12:00:00');

    $test = bootScheduleClinic();
    openWeekday($test->clinic, Weekday::Saturday, '08:00', '12:00');

    // Segunda 2026-08-10 às 14:00 cabe em 08:00–18:00 e nada tem a ver com o sábado.
    postScheduledAppointmentAt('2026-08-10T14:00:00')->assertCreated();

    expect(storedScheduleStartsAt())->toBe('2026-08-10 17:00:00');
});

// ─── Dia da semana lido no fuso da clínica ───────────────────────────────────

it('aplica a janela da sexta às 22h locais, ainda que o instante seja sábado em UTC', function (): void {
    Carbon::setTestNow('2026-08-07 12:00:00');

    $test = bootScheduleClinic();
    openWeekday($test->clinic, Weekday::Friday, '18:00', '23:30');
    openWeekday($test->clinic, Weekday::Saturday, '08:00', '12:00');

    // 22:00 de sexta em São Paulo = 01:00 de sábado em UTC. Só cabe na janela da
    // sexta; lido como sábado, estaria fora do funcionamento.
    postScheduledAppointmentAt('2026-08-07T22:00:00')->assertCreated();

    expect(storedScheduleStartsAt())->toBe('2026-08-08 01:00:00');

    // A recusa no mesmo horário virado cita a janela da sexta, não a do sábado.
    $response = postScheduledAppointmentAt('2026-08-07T23:00:00')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('starts_at', 'details');

    expect(scheduleErrors($response)[0])
        ->toBe('O atendimento precisa ocorrer dentro do horário de funcionamento da clínica (18:00 às 23:30).');

    $this->assertDatabaseCount('appointments', 1);
});

it('recusa as 22h de sexta pela grade da sexta quando é a sexta que está fechada', function (): void {
    Carbon::setTestNow('2026-08-07 12:00:00');

    $test = bootScheduleClinic();
    closeWeekdays($test->clinic, Weekday::Friday);
    openWeekday($test->clinic, Weekday::Saturday, '00:00', '23:00');

    // O sábado em UTC está aberto e comportaria 01:00; quem decide é a sexta local.
    $response = postScheduledAppointmentAt('2026-08-07T22:00:00')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('starts_at', 'details');

    expect(scheduleErrors($response)[0])
        ->toBe('A clínica não atende neste dia. A próxima data em que a clínica atende é 08/08/2026.');

    $this->assertDatabaseCount('appointments', 0);
});

// ─── Grade defeituosa ────────────────────────────────────────────────────────

it('falha explicitamente quando um dia atendido está sem janela na grade', function (): void {
    Carbon::setTestNow('2026-08-07 12:00:00');

    $clinic = Clinic::factory()->create();

    $clinic->businessHours()
        ->where('weekday', Weekday::Monday->value)
        ->update(['is_open' => true, 'opening_time' => null, 'closing_time' => null]);

    $rules = app(AppointmentTimeRules::class);

    // Segunda 2026-08-10, 12:00 UTC = 09:00 em São Paulo.
    $startsAt = Carbon::parse('2026-08-10 12:00:00', 'UTC');

    expect(fn () => $rules->assertWithinBusinessHours($clinic, $startsAt, $startsAt->copy()->addHour()))
        ->toThrow(RuntimeException::class, 'opening_time');
});
