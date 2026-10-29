<?php

declare(strict_types=1);

use App\Enums\AppointmentReminderReason;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\AppointmentReminder;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\AppointmentReminderFactory;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const MARK_NOW_UTC = '2026-11-03 13:00:00';
const MARK_AGENDA_DAY = '2026-11-04';

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse(MARK_NOW_UTC, 'UTC'));

    $this->clinic = Clinic::factory()->create([
        'timezone' => 'America/Sao_Paulo',
        'notify_appointment_reminder' => true,
        'notify_appointment_confirmation' => true,
    ]);
    $this->receptionist = markMember($this->clinic, 'receptionist');
    $this->procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->nextHour = 0;
});

function markMember(Clinic $clinic, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

function markAppointment(array $attributes = []): Appointment
{
    $test = test();
    $startsAt = CarbonImmutable::parse(MARK_AGENDA_DAY.' 08:00', 'America/Sao_Paulo')->addHours($test->nextHour++)->utc();

    return Appointment::factory()->create([
        'clinic_id' => $test->clinic->id,
        'client_id' => User::factory()->create(['clinic_id' => $test->clinic->id])->id,
        'professional_id' => User::factory()->professional($test->clinic)->create()->id,
        'procedure_id' => $test->procedure->id,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addHour(),
        ...$attributes,
    ]);
}

function markOf(Appointment $appointment): AppointmentReminderFactory
{
    return AppointmentReminder::factory()->state(['appointment_id' => $appointment->id]);
}

function agendaOfTheDay(): array
{
    Passport::actingAs(test()->receptionist);

    return collect(test()->getJson('/api/v1/appointments?date='.MARK_AGENDA_DAY)->assertOk()->json('data'))
        ->keyBy('id')
        ->all();
}

it('mostra na agenda a marca do lembrete de cada atendimento no formato do contrato, null sem marca e sem o hash do token', function (): void {
    $withoutMark = markAppointment();
    $queued = markOf(markAppointment())->create(['token_hash' => hash('sha256', 'token-enfileirado')]);
    $sent = markOf(markAppointment())->sent()->create(['token_hash' => hash('sha256', 'token-enviado')]);
    $notSent = collect(AppointmentReminderReason::cases())->mapWithKeys(fn (AppointmentReminderReason $reason): array => [
        $reason->value => markOf(markAppointment())->notSent($reason)->create(),
    ]);

    $agenda = agendaOfTheDay();

    expect($agenda)->toHaveCount(3 + count(AppointmentReminderReason::cases()))
        ->and($agenda[$withoutMark->id])->toHaveKey('reminder')
        ->and($agenda[$withoutMark->id]['reminder'])->toBeNull()
        ->and($agenda[$queued->appointment_id]['reminder'])->toBe(['status' => 'queued', 'reason' => null, 'sent_at' => null])
        ->and($agenda[$sent->appointment_id]['reminder'])->toBe(['status' => 'sent', 'reason' => null, 'sent_at' => '2026-11-03T13:00:00.000000Z']);

    foreach ($notSent as $reason => $reminder) {
        expect($agenda[$reminder->appointment_id]['reminder'])->toBe(['status' => 'not_sent', 'reason' => $reason, 'sent_at' => null]);
    }

    expect(json_encode($agenda))->not->toContain('token_hash')
        ->not->toContain($queued->token_hash)
        ->not->toContain($sent->token_hash);
});

it('carrega a marca do lembrete numa única consulta, qualquer que seja o número de atendimentos listados', function (Closure $arrange, string $role, string $url): void {
    foreach (range(1, 3) as $ignored) {
        markOf($arrange())->sent()->create();
    }

    Passport::actingAs(markMember($this->clinic, $role));

    $reminderQueries = 0;
    DB::listen(function (QueryExecuted $query) use (&$reminderQueries): void {
        if (str_contains($query->sql, 'from "appointment_reminders"')) {
            $reminderQueries++;
        }
    });

    $response = $this->getJson($url)->assertOk();

    expect(collect($response->json('data'))->pluck('reminder.status')->all())->toBe(['sent', 'sent', 'sent'])
        ->and($reminderQueries)->toBe(1);
})->with([
    'agenda do dia' => [fn (): Appointment => markAppointment(), 'receptionist', '/api/v1/appointments?date='.MARK_AGENDA_DAY],
    'atendimentos não finalizados' => [function (): Appointment {
        $endsAt = CarbonImmutable::parse(MARK_NOW_UTC, 'UTC')->subHours(2 + test()->nextHour++);

        return markAppointment(['status' => AppointmentStatus::InProgress, 'starts_at' => $endsAt->subHour(), 'ends_at' => $endsAt]);
    }, 'owner', '/api/v1/appointments/unfinished'],
]);

it('devolve a marca do lembrete na resposta de confirmar, iniciar e cancelar o atendimento', function (string $action, AppointmentStatus $status, array $body): void {
    $appointment = markAppointment(['status' => $status]);
    markOf($appointment)->notSent(AppointmentReminderReason::MissingEmail)->create();

    Passport::actingAs($this->receptionist);

    $this->patchJson("/api/v1/appointments/{$appointment->id}/{$action}", $body)
        ->assertOk()
        ->assertJsonPath('data.reminder', ['status' => 'not_sent', 'reason' => 'missing_email', 'sent_at' => null]);
})->with([
    'confirmar' => ['confirm', AppointmentStatus::Pending, []],
    'iniciar' => ['check-in', AppointmentStatus::Confirmed, []],
    'cancelar' => ['cancel', AppointmentStatus::Pending, ['reason' => 'Paciente desmarcou']],
]);

it('mostra na agenda e no detalhe a marca de cota esgotada gravada pela rotina da véspera', function (): void {
    config(['mail.reminder_budget.daily_limit' => 1]);
    DB::table('mail_daily_usage')->insert(['day' => '2026-11-03', 'sent' => 1]);
    $appointment = markAppointment();

    $this->artisan('appointments:send-reminders')->assertSuccessful();

    $expected = ['status' => 'not_sent', 'reason' => 'quota_exhausted', 'sent_at' => null];

    expect(agendaOfTheDay()[$appointment->id]['reminder'])->toBe($expected);

    $this->getJson("/api/v1/appointments/{$appointment->id}")
        ->assertOk()
        ->assertJsonPath('data.reminder', $expected);
});

it('não mostra no atendimento da clínica a marca gravada com o identificador de outra clínica', function (): void {
    $appointment = markAppointment();
    markOf($appointment)->sent()->create(['clinic_id' => Clinic::factory()->create()->id]);

    expect(agendaOfTheDay()[$appointment->id]['reminder'])->toBeNull();
});
