<?php

declare(strict_types=1);

use App\Enums\AppointmentReminderReason;
use App\Enums\AppointmentReminderStatus;
use App\Enums\AppointmentStatus;
use App\Enums\ClinicAccessStatus;
use App\Jobs\SendAppointmentReminder;
use App\Models\Appointment;
use App\Models\AppointmentReminder;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Models\Procedure;
use App\Models\UndeliverableAddress;
use App\Models\User;
use App\Notifications\PasswordChangedNotification;
use App\Services\Appointment\AppointmentReminderService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Tests\Support\FailingMailTransport;
use Tests\Support\RefusingQueue;

uses(RefreshDatabase::class);

const REMINDER_RUN_AT_UTC = '2026-11-03 13:00:00';

beforeEach(function (): void {
    config([
        'mail.from.address' => 'noreply@luxclin.test',
        'mail.from.name' => 'Luxclin',
        'app.frontend_url' => 'https://app.luxclin.example',
    ]);

    $this->travelTo(CarbonImmutable::parse(REMINDER_RUN_AT_UTC, 'UTC'));
});

function reminderClinic(array $attributes = []): Clinic
{
    return Clinic::factory()->create([
        'notify_appointment_reminder' => true,
        'notify_appointment_confirmation' => true,
        ...$attributes,
    ]);
}

function reminderAppointment(Clinic $clinic, string $localStart, array $attributes = []): Appointment
{
    $startsAt = CarbonImmutable::parse($localStart, $clinic->timezone)->utc();

    return Appointment::factory()->create([
        'clinic_id' => $clinic->id,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addHour(),
        ...$attributes,
    ]);
}

/**
 * @return Collection<int, Email>
 */
function remindersMailedTo(string $address): Collection
{
    return collect(app('mail.manager')->mailer('array')->getSymfonyTransport()->messages())
        ->map(fn ($sent) => $sent->getOriginalMessage())
        ->filter(fn (Email $email): bool => $email->getTo()[0]->getAddress() === $address)
        ->values();
}

function allMailedReminders(): int
{
    return count(app('mail.manager')->mailer('array')->getSymfonyTransport()->messages());
}

function reminderOf(Appointment $appointment): ?AppointmentReminder
{
    return AppointmentReminder::query()->withoutGlobalScope('tenant')->where('appointment_id', $appointment->id)->first();
}

function refuseReminderDelivery(): void
{
    app('mail.manager')->extend('recusa', fn (array $config): TransportInterface => new FailingMailTransport('domínio não verificado'));
    config(['mail.default' => 'recusa', 'mail.mailers.recusa' => ['transport' => 'recusa']]);
    app('mail.manager')->forgetMailers();
}

function restoreReminderDelivery(): void
{
    config(['mail.default' => 'array']);
    app('mail.manager')->forgetMailers();
}

function mailUsageTotal(): int
{
    return (int) DB::table('mail_daily_usage')->sum('sent');
}

function fillMailUsage(int $sentToday, int $sentEarlierThisMonth): void
{
    DB::table('mail_daily_usage')->insert([
        ['day' => '2026-11-03', 'sent' => $sentToday],
        ['day' => '2026-11-01', 'sent' => $sentEarlierThisMonth],
    ]);
}

it('envia um único lembrete ao atendimento pendente de amanhã, na data e hora do fuso de cada clínica, sem procedimento nem profissional', function (): void {
    $saoPaulo = reminderClinic(['name' => 'Clínica Aurora']);
    $manaus = reminderClinic(['name' => 'Clínica Rio Negro', 'timezone' => 'America/Manaus']);
    $procedure = Procedure::factory()->create(['clinic_id' => $saoPaulo->id, 'name' => 'Peeling de diamante']);
    $professional = User::factory()->create(['clinic_id' => $saoPaulo->id, 'name' => 'Helena Prado Vasconcelos']);
    $inSaoPaulo = reminderAppointment($saoPaulo, '2026-11-04 14:00', ['procedure_id' => $procedure->id, 'professional_id' => $professional->id]);
    $inManaus = reminderAppointment($manaus, '2026-11-04 08:00');

    $this->artisan('appointments:send-reminders')->assertSuccessful();
    $this->artisan('appointments:send-reminders')->assertSuccessful();

    $mailSaoPaulo = remindersMailedTo($inSaoPaulo->client->email);
    $mailManaus = remindersMailedTo($inManaus->client->email);

    expect($mailSaoPaulo)->toHaveCount(1)
        ->and($mailManaus)->toHaveCount(1)
        ->and(AppointmentReminder::query()->withoutGlobalScope('tenant')->count())->toBe(2);

    $text = $mailSaoPaulo->first()->getTextBody();
    $html = $mailSaoPaulo->first()->getHtmlBody();

    expect($text)->toContain('04/11/2026')->toContain('14h00')->toContain('Clínica Aurora')
        ->and($mailManaus->first()->getTextBody())->toContain('04/11/2026')->toContain('08h00')->toContain('Clínica Rio Negro');

    foreach ([$text, $html] as $body) {
        expect($body)->not->toContain('Peeling de diamante')->not->toContain('Helena Prado Vasconcelos');
    }

    expect(preg_match('#https://app\.luxclin\.example/confirm-appointment\?token=([A-Za-z0-9]{64})(?![A-Za-z0-9])#', $text, $link))->toBe(1);

    $reminder = reminderOf($inSaoPaulo);

    expect($reminder->status)->toBe(AppointmentReminderStatus::Sent)
        ->and($reminder->sent_at)->not->toBeNull()
        ->and($reminder->token_hash)->toBe(hash('sha256', $link[1]))
        ->and(AppointmentReminder::query()->withoutGlobalScope('tenant')->where('token_hash', $link[1])->exists())->toBeFalse();
});

it('não envia nem marca o atendimento fora da regra de pendente amanhã no fuso da clínica', function (string $timezone, string $localStart, AppointmentStatus $status): void {
    $clinic = reminderClinic(['timezone' => $timezone]);
    $appointment = reminderAppointment($clinic, $localStart, ['status' => $status]);

    $this->artisan('appointments:send-reminders')->assertSuccessful();

    expect(allMailedReminders())->toBe(0)
        ->and(reminderOf($appointment))->toBeNull();
})->with([
    'confirmado' => ['America/Sao_Paulo', '2026-11-04 14:00', AppointmentStatus::Confirmed],
    'cancelado' => ['America/Sao_Paulo', '2026-11-04 14:00', AppointmentStatus::Cancelled],
    'falta' => ['America/Sao_Paulo', '2026-11-04 14:00', AppointmentStatus::NoShow],
    'hoje' => ['America/Sao_Paulo', '2026-11-03 18:00', AppointmentStatus::Pending],
    'depois de amanhã' => ['America/Sao_Paulo', '2026-11-05 09:00', AppointmentStatus::Pending],
    'hoje em Manaus, embora já seja amanhã em São Paulo' => ['America/Manaus', '2026-11-03 23:30', AppointmentStatus::Pending],
]);

it('a rotina não marca nem enfileira o atendimento pendente de amanhã que está em revisão pela clínica, e enfileira o vizinho fora de revisão', function (): void {
    Queue::fake([SendAppointmentReminder::class]);
    $clinic = reminderClinic();
    $underReview = reminderAppointment($clinic, '2026-11-04 14:00', ['review_reason' => 'Sala em manutenção']);
    $regular = reminderAppointment($clinic, '2026-11-04 16:00');

    $this->artisan('appointments:send-reminders')->assertSuccessful();

    expect(reminderOf($underReview))->toBeNull()
        ->and(reminderOf($regular)->status)->toBe(AppointmentReminderStatus::Queued)
        ->and(Queue::pushed(SendAppointmentReminder::class))->toHaveCount(1);
});

it('marca como não enviado, com o motivo, a paciente sem e-mail ou com endereço devolvido', function (?string $email, bool $bounced, AppointmentReminderReason $reason): void {
    $clinic = reminderClinic();
    $client = User::factory()->create(['email' => $email]);
    $appointment = reminderAppointment($clinic, '2026-11-04 14:00', ['client_id' => $client->id]);

    if ($bounced) {
        UndeliverableAddress::factory()->create(['address' => $email]);
    }

    $this->artisan('appointments:send-reminders')->assertSuccessful();

    $reminder = reminderOf($appointment);

    expect(allMailedReminders())->toBe(0)
        ->and($reminder->status)->toBe(AppointmentReminderStatus::NotSent)
        ->and($reminder->reason)->toBe($reason)
        ->and($reminder->token_hash)->toBeNull();
})->with([
    'sem e-mail' => [null, false, AppointmentReminderReason::MissingEmail],
    'endereço na lista de devolvidos' => ['devolvido@paciente.test', true, AppointmentReminderReason::UndeliverableAddress],
]);

it('não envia nem marca o atendimento da clínica com o lembrete desligado, mesmo com outra clínica ligada no mesmo dia', function (): void {
    $on = reminderClinic();
    $off = reminderClinic(['notify_appointment_reminder' => false]);
    $onAppointment = reminderAppointment($on, '2026-11-04 14:00');
    $offAppointment = reminderAppointment($off, '2026-11-04 14:00');

    $this->artisan('appointments:send-reminders')->assertSuccessful();

    expect(remindersMailedTo($onAppointment->client->email))->toHaveCount(1)
        ->and(remindersMailedTo($offAppointment->client->email))->toHaveCount(0)
        ->and(reminderOf($offAppointment))->toBeNull();
});

it('com a confirmação desligada, envia o lembrete sem botão de confirmar e sem token', function (): void {
    $clinic = reminderClinic(['notify_appointment_confirmation' => false]);
    $appointment = reminderAppointment($clinic, '2026-11-04 14:00');

    $this->artisan('appointments:send-reminders')->assertSuccessful();

    $mail = remindersMailedTo($appointment->client->email);
    $reminder = reminderOf($appointment);

    expect($mail)->toHaveCount(1)
        ->and($mail->first()->getHtmlBody())->not->toContain('confirm-appointment')->not->toContain('Confirmar presença')
        ->and($mail->first()->getTextBody())->not->toContain('confirm-appointment')
        ->and($reminder->status)->toBe(AppointmentReminderStatus::Sent)
        ->and($reminder->token_hash)->toBeNull();
});

it('não envia lembrete da clínica sem acesso de escrita, mesmo com outra clínica ativa no mesmo dia', function (Closure $makeClinic): void {
    $activeAppointment = reminderAppointment(reminderClinic(), '2026-11-04 14:00');
    $appointment = reminderAppointment($makeClinic(), '2026-11-04 14:00');

    $this->artisan('appointments:send-reminders')->assertSuccessful();

    expect(remindersMailedTo($activeAppointment->client->email))->toHaveCount(1)
        ->and(remindersMailedTo($appointment->client->email))->toHaveCount(0)
        ->and(reminderOf($appointment))->toBeNull();
})->with([
    'teste gratuito vencido' => fn (): Clinic => Clinic::factory()->trialExpired()->create([
        'notify_appointment_reminder' => true,
    ]),
    'assinatura suspensa' => function (): Clinic {
        $clinic = reminderClinic(['access_status' => ClinicAccessStatus::Suspended]);
        ClinicSubscription::factory()->until(now()->subDays(10))->create(['clinic_id' => $clinic->id]);

        return $clinic;
    },
    'acesso bloqueado' => function (): Clinic {
        $clinic = reminderClinic(['access_status' => ClinicAccessStatus::Blocked]);
        ClinicSubscription::factory()->until(now()->subDays(60))->create(['clinic_id' => $clinic->id]);

        return $clinic;
    },
]);

it('com a cota do dia ou do mês esgotada, não envia lembrete, marca cota esgotada e registra um único erro', function (int $sentToday, int $sentEarlierThisMonth): void {
    fillMailUsage($sentToday, $sentEarlierThisMonth);
    $clinic = reminderClinic();
    $first = reminderAppointment($clinic, '2026-11-04 09:00');
    $second = reminderAppointment($clinic, '2026-11-04 15:00');
    Log::spy();

    $this->artisan('appointments:send-reminders')->assertSuccessful();

    expect(allMailedReminders())->toBe(0);

    foreach ([$first, $second] as $appointment) {
        expect(reminderOf($appointment)->status)->toBe(AppointmentReminderStatus::NotSent)
            ->and(reminderOf($appointment)->reason)->toBe(AppointmentReminderReason::QuotaExhausted);
    }

    Log::shouldHaveReceived('error')->once();
})->with([
    'dia em 60' => [60, 0],
    'mês em 2400' => [0, 2400],
]);

it('com folga para um só lembrete, envia o atendimento que começa mais cedo entre todas as clínicas', function (): void {
    fillMailUsage(59, 0);
    $manaus = reminderClinic(['timezone' => 'America/Manaus']);
    $saoPaulo = reminderClinic();
    $laterInstant = reminderAppointment($manaus, '2026-11-04 09:30');
    $earlierInstant = reminderAppointment($saoPaulo, '2026-11-04 10:00');

    $this->artisan('appointments:send-reminders')->assertSuccessful();

    expect(remindersMailedTo($earlierInstant->client->email))->toHaveCount(1)
        ->and(remindersMailedTo($laterInstant->client->email))->toHaveCount(0)
        ->and(reminderOf($earlierInstant)->status)->toBe(AppointmentReminderStatus::Sent)
        ->and(reminderOf($laterInstant)->reason)->toBe(AppointmentReminderReason::QuotaExhausted);
});

it('na hora de enviar, descarta a marca sem enviar se o atendimento deixou de ser pendente amanhã, entrou em revisão ou a clínica deixou de receber lembrete', function (Closure $change): void {
    Queue::fake([SendAppointmentReminder::class]);
    $clinic = reminderClinic();
    $appointment = reminderAppointment($clinic, '2026-11-04 14:00');

    $this->artisan('appointments:send-reminders')->assertSuccessful();

    $change($appointment, $clinic);
    Queue::pushed(SendAppointmentReminder::class)->first()->handle(app(AppointmentReminderService::class));

    expect(allMailedReminders())->toBe(0)
        ->and(reminderOf($appointment))->toBeNull();
})->with([
    'atendimento confirmado' => fn (Appointment $appointment) => DB::table('appointments')
        ->where('id', $appointment->id)->update(['status' => AppointmentStatus::Confirmed->value]),
    'atendimento entrou em revisão' => fn (Appointment $appointment) => DB::table('appointments')
        ->where('id', $appointment->id)->update(['review_reason' => 'Profissional desativado']),
    'lembrete desligado na clínica' => fn (Appointment $appointment, Clinic $clinic) => DB::table('clinics')
        ->where('id', $clinic->id)->update(['notify_appointment_reminder' => false]),
    'remarcado para depois de amanhã' => fn (Appointment $appointment) => DB::table('appointments')
        ->where('id', $appointment->id)->update([
            'starts_at' => CarbonImmutable::parse('2026-11-05 14:00', 'America/Sao_Paulo')->utc(),
            'ends_at' => CarbonImmutable::parse('2026-11-05 15:00', 'America/Sao_Paulo')->utc(),
        ]),
    'clínica perdeu a escrita' => fn (Appointment $appointment, Clinic $clinic) => DB::table('clinics')
        ->where('id', $clinic->id)->update([
            'access_status' => ClinicAccessStatus::TrialExpired->value,
            'trial_ends_at' => now()->subDay(),
        ]),
]);

it('marca como não enviado por falta de e-mail o paciente anonimizado, sem enviar', function (): void {
    $client = User::factory()->create([
        'email' => 'anon-'.Str::uuid().'@anonimizado.invalid',
        'anonymized_at' => now()->subMonth(),
    ]);
    $appointment = reminderAppointment(reminderClinic(), '2026-11-04 14:00', ['client_id' => $client->id]);

    $this->artisan('appointments:send-reminders')->assertSuccessful();

    expect(allMailedReminders())->toBe(0)
        ->and(reminderOf($appointment)->status)->toBe(AppointmentReminderStatus::NotSent)
        ->and(reminderOf($appointment)->reason)->toBe(AppointmentReminderReason::MissingEmail);
});

it('não envia o lembrete ao paciente anonimizado entre a marca e o envio', function (): void {
    Queue::fake([SendAppointmentReminder::class]);
    $appointment = reminderAppointment(reminderClinic(), '2026-11-04 14:00');

    $this->artisan('appointments:send-reminders')->assertSuccessful();

    DB::table('users')->where('id', $appointment->client_id)->update([
        'email' => 'anon-'.Str::uuid().'@anonimizado.invalid',
        'anonymized_at' => now(),
    ]);
    Queue::pushed(SendAppointmentReminder::class)->first()->handle(app(AppointmentReminderService::class));

    expect(allMailedReminders())->toBe(0)
        ->and(reminderOf($appointment)->status)->toBe(AppointmentReminderStatus::NotSent)
        ->and(reminderOf($appointment)->reason)->toBe(AppointmentReminderReason::MissingEmail);
});

it('com a fila recusando o dispatch, apaga a marca e reporta a falha, e a rodada seguinte do dia recria a marca e envia', function (): void {
    $appointment = reminderAppointment(reminderClinic(), '2026-11-04 14:00');
    app('queue')->extend('recusa', fn (): RefusingQueue => new RefusingQueue);
    config(['queue.connections.recusa' => ['driver' => 'recusa'], 'queue.default' => 'recusa']);

    $this->artisan('appointments:send-reminders')->assertFailed();

    expect(reminderOf($appointment))->toBeNull()
        ->and(allMailedReminders())->toBe(0);

    config(['queue.default' => 'sync']);

    $this->artisan('appointments:send-reminders')->assertSuccessful();

    expect(remindersMailedTo($appointment->client->email))->toHaveCount(1)
        ->and(reminderOf($appointment)->status)->toBe(AppointmentReminderStatus::Sent);
});

it('relança a falha do transporte para a fila tentar de novo e, esgotadas as tentativas, marca falha no envio', function (): void {
    Queue::fake([SendAppointmentReminder::class]);
    $appointment = reminderAppointment(reminderClinic(), '2026-11-04 14:00');

    $this->artisan('appointments:send-reminders')->assertSuccessful();

    refuseReminderDelivery();

    $job = Queue::pushed(SendAppointmentReminder::class)->first();

    expect(fn () => $job->handle(app(AppointmentReminderService::class)))->toThrow(TransportException::class)
        ->and(reminderOf($appointment)->status)->toBe(AppointmentReminderStatus::Queued);

    $job->failed(new TransportException('domínio não verificado'));

    expect(reminderOf($appointment)->status)->toBe(AppointmentReminderStatus::NotSent)
        ->and(reminderOf($appointment)->reason)->toBe(AppointmentReminderReason::DeliveryFailed);
});

it('o worker que tenta de novo o lembrete recusado pelo transporte envia uma vez só, conta um envio e marca enviado', function (): void {
    config(['queue.default' => 'database']);
    $appointment = reminderAppointment(reminderClinic(), '2026-11-04 14:00');

    $this->artisan('appointments:send-reminders')->assertSuccessful();

    refuseReminderDelivery();
    $this->artisan('queue:work', ['--once' => true, '--tries' => 3, '--backoff' => 0]);

    expect(reminderOf($appointment)->status)->toBe(AppointmentReminderStatus::Queued)
        ->and(DB::table('jobs')->count())->toBe(1)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(mailUsageTotal())->toBe(0);

    restoreReminderDelivery();
    $this->artisan('queue:work', ['--once' => true, '--tries' => 3, '--backoff' => 0]);

    expect(reminderOf($appointment)->status)->toBe(AppointmentReminderStatus::Sent)
        ->and(remindersMailedTo($appointment->client->email))->toHaveCount(1)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(mailUsageTotal())->toBe(1);
});

it('com a trava do orçamento presa por outro worker, espera e devolve o lembrete à fila sem enviar, sem contar e sem mexer na marca', function (): void {
    Queue::fake([SendAppointmentReminder::class]);
    $appointment = reminderAppointment(reminderClinic(), '2026-11-04 14:00');

    $this->artisan('appointments:send-reminders')->assertSuccessful();

    $otherWorker = Cache::lock('appointment-reminder-budget', 45);
    expect($otherWorker->get())->toBeTrue();

    Sleep::fake(syncWithCarbon: true);
    $start = CarbonImmutable::now();
    $job = Queue::pushed(SendAppointmentReminder::class)->first();

    expect(fn () => $job->handle(app(AppointmentReminderService::class)))->toThrow(LockTimeoutException::class)
        ->and($start->diffInSeconds(CarbonImmutable::now()))->toBeGreaterThanOrEqual(29.0)->toBeLessThanOrEqual(31.0)
        ->and(reminderOf($appointment)->status)->toBe(AppointmentReminderStatus::Queued)
        ->and(allMailedReminders())->toBe(0)
        ->and(mailUsageTotal())->toBe(0);

    $otherWorker->release();
    $job->handle(app(AppointmentReminderService::class));

    expect(reminderOf($appointment)->status)->toBe(AppointmentReminderStatus::Sent)
        ->and(allMailedReminders())->toBe(1)
        ->and(mailUsageTotal())->toBe(1);
});

it('troca no lembrete o rodapé de conta associada e a linha de suporte da Luxclin pelo rodapé da clínica, em HTML e texto, e mantém os dois nos outros e-mails', function (): void {
    $appointment = reminderAppointment(reminderClinic(['name' => 'Clínica Aurora']), '2026-11-04 14:00');
    $user = User::factory()->create();

    $this->artisan('appointments:send-reminders')->assertSuccessful();
    $user->notify(new PasswordChangedNotification($user->email));

    $reminder = remindersMailedTo($appointment->client->email)->first();
    $other = remindersMailedTo($user->email)->first();

    $support = (string) config('mail.brand.support_address');

    foreach ([$reminder->getHtmlBody(), $reminder->getTextBody()] as $body) {
        expect($body)->toContain('Não quer receber? Fale com a clínica.')
            ->not->toContain('conta associada')
            ->not->toContain('Precisa de ajuda?')
            ->not->toContain($support);
    }

    foreach ([$other->getHtmlBody(), $other->getTextBody()] as $body) {
        expect($body)->toContain('conta associada')
            ->toContain('Precisa de ajuda?')
            ->toContain($support)
            ->not->toContain('Não quer receber');
    }

    expect($reminder->getHtmlBody())->toMatch('#class="break-all"[^>]*>https://app\.luxclin\.example/confirm-appointment\?token=#');
});

it('mostra no rodapé o nome da clínica com sublinhado e asterisco literal, sem barra invertida no texto nem ênfase no HTML', function (): void {
    $appointment = reminderAppointment(reminderClinic(['name' => 'Clínica *Bella_Pele*']), '2026-11-04 14:00');

    $this->artisan('appointments:send-reminders')->assertSuccessful();

    $mail = remindersMailedTo($appointment->client->email)->first();

    expect($mail->getTextBody())->toContain('em nome da Clínica *Bella_Pele*.')
        ->and($mail->getHtmlBody())->toContain('em nome da Clínica *Bella_Pele*.')
        ->not->toContain('<em>')
        ->not->toContain('<strong>');
});

function replyToOf(Email $email): array
{
    return array_map(fn ($address) => $address->getAddress(), $email->getReplyTo());
}

it('responde o lembrete só para o e-mail da clínica e mantém o Reply-To global nos outros e-mails', function (): void {
    $appointment = reminderAppointment(reminderClinic(['email' => 'recepcao@aurora.example']), '2026-11-04 14:00');
    $user = User::factory()->create();

    $this->artisan('appointments:send-reminders')->assertSuccessful();
    $user->notify(new PasswordChangedNotification($user->email));

    expect(replyToOf(remindersMailedTo($appointment->client->email)->first()))->toBe(['recepcao@aurora.example'])
        ->and(replyToOf(remindersMailedTo($user->email)->first()))->toBe([(string) config('mail.reply_to.address')]);
});

it('responde o lembrete para o Reply-To global quando o e-mail da clínica não é um endereço válido', function (?string $clinicEmail): void {
    $appointment = reminderAppointment(reminderClinic(['email' => $clinicEmail]), '2026-11-04 14:00');

    $this->artisan('appointments:send-reminders')->assertSuccessful();

    expect(replyToOf(remindersMailedTo($appointment->client->email)->first()))->toBe([(string) config('mail.reply_to.address')]);
})->with([
    'sem e-mail' => [null],
    'texto que não é e-mail' => ['recepcao da clinica'],
    'só espaços' => ['   '],
    'quebra de linha com cabeçalho injetado' => ["recepcao@aurora.example\r\nBcc: ataque@evil.example"],
    'quebra de linha simples' => ["recepcao@aurora.example\nataque@evil.example"],
]);
