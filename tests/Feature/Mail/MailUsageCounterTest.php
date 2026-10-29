<?php

declare(strict_types=1);

use App\Enums\OperatorAlertType;
use App\Models\User;
use App\Notifications\OperatorAlertNotification;
use App\Notifications\PasswordChangedNotification;
use App\Repositories\Contracts\MailUsageRepositoryInterface;
use App\Services\Mail\MailUsageCounter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Tests\Support\FailingMailTransport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'mail.from.address' => 'noreply@luxclin.test',
        'mail.from.name' => 'Luxclin',
    ]);
});

it('conta cada e-mail enviado no dia de São Paulo, virando à meia-noite de lá e não à do UTC', function (): void {
    $counter = app(MailUsageCounter::class);

    $this->travelTo(CarbonImmutable::parse('2026-10-31 02:30:00', 'UTC'));
    Mail::raw('primeiro', fn ($message) => $message->to('a@luxclin.test'));
    Mail::raw('segundo', fn ($message) => $message->to('b@luxclin.test'));

    expect($counter->sentToday())->toBe(2);

    $this->travelTo(CarbonImmutable::parse('2026-10-31 03:30:00', 'UTC'));
    Mail::raw('terceiro', fn ($message) => $message->to('c@luxclin.test'));

    expect($counter->sentToday())->toBe(1);

    $this->assertDatabaseHas('mail_daily_usage', ['day' => '2026-10-30', 'sent' => 2]);
    $this->assertDatabaseHas('mail_daily_usage', ['day' => '2026-10-31', 'sent' => 1]);
});

it('soma os dias no total do mês e abre um mês novo no dia 1 de São Paulo', function (): void {
    $counter = app(MailUsageCounter::class);

    $this->travelTo(CarbonImmutable::parse('2026-10-15 15:00:00', 'UTC'));
    Mail::raw('meio do mês', fn ($message) => $message->to('a@luxclin.test'));

    $this->travelTo(CarbonImmutable::parse('2026-10-31 12:00:00', 'UTC'));
    Mail::raw('último dia', fn ($message) => $message->to('b@luxclin.test'));
    Mail::raw('último dia de novo', fn ($message) => $message->to('c@luxclin.test'));

    $this->travelTo(CarbonImmutable::parse('2026-11-01 02:59:00', 'UTC'));
    expect($counter->sentThisMonth())->toBe(3);

    $this->travelTo(CarbonImmutable::parse('2026-11-01 03:01:00', 'UTC'));
    expect($counter->sentThisMonth())->toBe(0);

    Mail::raw('novembro', fn ($message) => $message->to('d@luxclin.test'));
    expect($counter->sentThisMonth())->toBe(1);
});

it('só conta a notificação enfileirada quando a fila de fato a entrega', function (): void {
    Queue::fake();
    $counter = app(MailUsageCounter::class);

    Notification::route('mail', 'operador@luxclin.test')
        ->notify(new OperatorAlertNotification(OperatorAlertType::TrialClinicRetained, 'Clínica retida.', []));

    expect($counter->sentToday())->toBe(0);

    $jobs = Queue::pushed(SendQueuedNotifications::class);
    expect($jobs)->toHaveCount(1);

    $jobs->first()->handle(app(ChannelManager::class));

    expect($counter->sentToday())->toBe(1);
});

it('não conta o envio que o transporte recusa', function (): void {
    app('mail.manager')->extend(
        'recusa',
        fn (array $config): TransportInterface => new FailingMailTransport('domínio não verificado')
    );
    config([
        'mail.default' => 'recusa',
        'mail.mailers.recusa' => ['transport' => 'recusa'],
    ]);
    app('mail.manager')->forgetMailers();

    expect(fn () => Mail::raw('não sai', fn ($message) => $message->to('a@luxclin.test')))
        ->toThrow(TransportException::class);

    expect(app(MailUsageCounter::class)->sentToday())->toBe(0);
});

it('envia o e-mail do sistema mesmo com o orçamento do lembrete esgotado', function (): void {
    config(['mail.reminder_budget.daily_limit' => 1, 'mail.reminder_budget.monthly_limit' => 1]);
    Mail::raw('esgota o orçamento', fn ($message) => $message->to('a@luxclin.test'));

    $user = User::factory()->create();
    $user->notify(new PasswordChangedNotification($user->email));

    $delivered = collect(app('mail.manager')->mailer('array')->getSymfonyTransport()->messages())
        ->filter(fn ($sent) => $sent->getEnvelope()->getRecipients()[0]->getAddress() === $user->email);

    expect($delivered)->toHaveCount(1)
        ->and(app(MailUsageCounter::class)->sentToday())->toBe(2);
});

it('entrega o e-mail e registra o erro quando a contagem do envio falha', function (): void {
    app()->bind(MailUsageRepositoryInterface::class, fn () => new class implements MailUsageRepositoryInterface
    {
        public function increment(string $day): void
        {
            throw new RuntimeException('banco do contador fora do ar');
        }

        public function sentOn(string $day): int
        {
            return 0;
        }

        public function sentBetween(string $firstDay, string $lastDay): int
        {
            return 0;
        }
    });
    Log::spy();

    Mail::raw('sai mesmo assim', fn ($message) => $message->to('a@luxclin.test'));

    expect(app('mail.manager')->mailer('array')->getSymfonyTransport()->messages())->toHaveCount(1);
    Log::shouldHaveReceived('error')->once();
});
