<?php

declare(strict_types=1);

use App\Enums\ClinicAccessStatus;
use App\Enums\ClinicNotice;
use App\Models\Clinic;
use App\Models\ClinicNoticeMark;
use App\Models\ClinicSubscription;
use App\Models\UndeliverableAddress;
use App\Models\User;
use App\Notifications\SubscriptionBlockWarningNotification;
use App\Repositories\Contracts\BillingAuditRepositoryInterface;
use App\Repositories\Contracts\ClinicNoticeMarkRepositoryInterface;
use App\Repositories\Eloquent\BillingAuditRepository;
use App\Repositories\Eloquent\ClinicNoticeMarkRepository;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\FakeAbacatePay;

uses(RefreshDatabase::class);

const NOTICE_PERIOD_END = '2026-03-31 12:00:00';

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-03-10 12:00:00', 'UTC'));
    Notification::fake();
    FakeAbacatePay::install();
    config(['billing.operator_alert_email' => 'operador@luxclin.test']);
    $this->log = captureLogLines();
});

function noticeClinic(array $subscription = []): Clinic
{
    $clinic = Clinic::factory()->create();

    ClinicSubscription::factory()->gateway()->create([
        'clinic_id' => $clinic->id,
        'current_period_start' => Carbon::parse('2026-03-01 12:00:00', 'UTC'),
        'current_period_end' => Carbon::parse(NOTICE_PERIOD_END, 'UTC'),
        ...$subscription,
    ]);

    return $clinic;
}

function noticeMember(Clinic $clinic, string $role, array $attributes = []): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);
    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true, ...$attributes]);
    $user->assignRole($role);

    return $user;
}

function noticeRoutineAt(string $instant): void
{
    test()->travelTo(Carbon::parse($instant, 'UTC'));
    test()->artisan('billing:process')->assertSuccessful();
}

function noticeAlerts(string $log): array
{
    preg_match_all('/"alert":"([a-z_]+)"/', $log, $matches);

    return $matches[1];
}

it('manda pela rotina cada aviso da régua uma vez só, no dia dele no fuso da clínica, a todos os owners ativos e a ninguém mais', function (bool $canceled, array $steps, string $blockDate): void {
    $clinic = noticeClinic(['canceled_at' => $canceled ? Carbon::parse('2026-03-05 09:00:00', 'UTC') : null]);
    $owners = [noticeMember($clinic, 'owner'), noticeMember($clinic, 'owner')];
    $others = [noticeMember($clinic, 'admin'), noticeMember($clinic, 'professional')];

    foreach ($steps as [$instant, $expected]) {
        noticeRoutineAt($instant);

        foreach ($owners as $owner) {
            expect(clinicNoticesSentTo($owner))->toBe($expected, "aos owners em {$instant}");
        }
    }

    foreach ($others as $other) {
        expect(clinicNoticesSentTo($other))->toBe([]);
    }

    Notification::assertSentTo($owners[0], SubscriptionBlockWarningNotification::class, fn (SubscriptionBlockWarningNotification $notification): bool => str_contains($notification->toMail()->subject, $blockDate));
})->with([
    'em atraso: lembrete no 5º dia local do fim do período, suspensão, aviso 7 dias locais antes do bloqueio e bloqueio' => [false, [
        ['2026-04-05 02:59:00', []],
        ['2026-04-05 03:00:00', ['SubscriptionGraceReminderNotification' => 1]],
        ['2026-04-05 20:00:00', ['SubscriptionGraceReminderNotification' => 1]],
        ['2026-04-07 12:00:00', ['SubscriptionGraceReminderNotification' => 1, 'SubscriptionSuspendedNotification' => 1]],
        ['2026-04-30 02:59:00', ['SubscriptionGraceReminderNotification' => 1, 'SubscriptionSuspendedNotification' => 1]],
        ['2026-04-30 03:00:00', ['SubscriptionBlockWarningNotification' => 1, 'SubscriptionGraceReminderNotification' => 1, 'SubscriptionSuspendedNotification' => 1]],
        ['2026-05-07 12:00:00', ['SubscriptionBlockWarningNotification' => 1, 'SubscriptionBlockedNotification' => 1, 'SubscriptionGraceReminderNotification' => 1, 'SubscriptionSuspendedNotification' => 1]],
        ['2026-05-20 12:00:00', ['SubscriptionBlockWarningNotification' => 1, 'SubscriptionBlockedNotification' => 1, 'SubscriptionGraceReminderNotification' => 1, 'SubscriptionSuspendedNotification' => 1]],
    ], '07/05/2026'],
    'cancelada no período: cancelamento efetivado no fim dele, aviso 7 dias locais antes do bloqueio e bloqueio' => [true, [
        ['2026-03-31 11:59:00', []],
        ['2026-03-31 12:00:00', ['SubscriptionCanceledNotification' => 1]],
        ['2026-04-23 02:59:00', ['SubscriptionCanceledNotification' => 1]],
        ['2026-04-23 03:00:00', ['SubscriptionBlockWarningNotification' => 1, 'SubscriptionCanceledNotification' => 1]],
        ['2026-04-30 12:00:00', ['SubscriptionBlockWarningNotification' => 1, 'SubscriptionBlockedNotification' => 1, 'SubscriptionCanceledNotification' => 1]],
        ['2026-05-20 12:00:00', ['SubscriptionBlockWarningNotification' => 1, 'SubscriptionBlockedNotification' => 1, 'SubscriptionCanceledNotification' => 1]],
    ], '30/04/2026'],
]);

it('manda o aviso a um admin ativo quando nenhum owner ativo recebe e-mail', function (): void {
    $clinic = noticeClinic();
    noticeMember($clinic, 'owner', ['is_active' => false]);
    $bounced = noticeMember($clinic, 'owner');
    UndeliverableAddress::factory()->create(['address' => $bounced->email]);
    $admin = noticeMember($clinic, 'admin');
    $newerAdmin = noticeMember($clinic, 'admin', ['created_at' => now()->addDay()]);

    $this->travelTo(Carbon::parse('2026-04-05 12:00:00', 'UTC'));
    $this->artisan('billing:process')
        ->expectsOutputToContain('enviado a um admin')
        ->assertSuccessful();

    expect(clinicNoticesSentTo($admin))->toBe(['SubscriptionGraceReminderNotification' => 1])
        ->and(clinicNoticesSentTo($newerAdmin))->toBe([])
        ->and(ClinicNoticeMark::query()->withoutGlobalScopes()->sole()->only(['notice', 'sent_to_admin']))->toBe(['notice' => ClinicNotice::GraceReminder, 'sent_to_admin' => true]);
});

it('alerta o operador sem gravar a marca quando nenhum owner ou admin ativo recebe e-mail, e manda o aviso quando alguém passa a receber', function (): void {
    $clinic = noticeClinic();
    noticeMember($clinic, 'admin', ['is_active' => false]);
    noticeMember($clinic, 'professional');

    noticeRoutineAt('2026-04-05 12:00:00');

    expect(noticeAlerts(($this->log)()))->toBe(['clinic_notice_undelivered'])
        ->and(ClinicNoticeMark::query()->withoutGlobalScopes()->exists())->toBeFalse();

    $owner = noticeMember($clinic, 'owner');
    noticeRoutineAt('2026-04-06 12:00:00');

    expect(clinicNoticesSentTo($owner))->toBe(['SubscriptionGraceReminderNotification' => 1]);
});

it('aponta a nova tentativa dos avisos pendentes e termina com falha quando ela falha inteira', function (): void {
    app()->bind(ClinicNoticeMarkRepositoryInterface::class, fn () => new class extends ClinicNoticeMarkRepository
    {
        // Falha na leitura dos pendentes, como o banco recusando a consulta; não reproduz a falha no meio do lote.
        public function pendingAttemptedBefore(CarbonInterface $before): Collection
        {
            throw new RuntimeException('consulta recusada');
        }
    });

    $this->artisan('billing:process')
        ->expectsOutputToContain('avisos pendentes')
        ->expectsOutputToContain('A nova tentativa dos avisos por e-mail pendentes falhou, ver log.')
        ->assertFailed();
});

it('aponta a falha da rotina numa clínica antes da falha dos avisos pendentes quando as duas acontecem na mesma execução', function (): void {
    noticeClinic();
    app()->bind(BillingAuditRepositoryInterface::class, fn () => new class extends BillingAuditRepository
    {
        // Falha em toda mudança de acesso, como um erro no meio da transação da clínica; não reproduz queda de conexão.
        public function recordAccessChange(Clinic $clinic, ClinicAccessStatus $from, ?ClinicSubscription $subscription): void
        {
            throw new RuntimeException('falha ao registrar');
        }
    });
    app()->bind(ClinicNoticeMarkRepositoryInterface::class, fn () => new class extends ClinicNoticeMarkRepository
    {
        // Falha na leitura dos pendentes, como o banco recusando a consulta; não reproduz a falha no meio do lote.
        public function pendingAttemptedBefore(CarbonInterface $before): Collection
        {
            throw new RuntimeException('consulta recusada');
        }
    });
    $this->travelTo(Carbon::parse('2026-04-05 12:00:00', 'UTC'));

    $this->artisan('billing:process')
        ->expectsOutputToContain('A rotina falhou em 1 clínica(s), ver log.')
        ->doesntExpectOutputToContain('A nova tentativa dos avisos por e-mail pendentes falhou, ver log.')
        ->assertFailed();
});

it('termina com falha sem gravar a marca quando o despacho do aviso é recusado, sem desfazer a régua gravada', function (): void {
    $clinic = noticeClinic();
    $owner = noticeMember($clinic, 'owner');
    config([
        'mail.default' => 'smtp',
        'mail.mailers.smtp.url' => null,
        'mail.mailers.smtp.host' => 'smtp.resend.com',
        'app.frontend_url' => 'http://localhost:3000',
    ]);

    $this->travelTo(Carbon::parse('2026-04-05 12:00:00', 'UTC'));
    $this->artisan('billing:process')
        ->expectsOutputToContain('O aviso por e-mail falhou')
        ->assertFailed();

    expect($clinic->fresh()->access_status->value)->toBe('past_due')
        ->and(clinicNoticesSentTo($owner))->toBe([])
        ->and(ClinicNoticeMark::query()->withoutGlobalScopes()->exists())->toBeFalse();
});
