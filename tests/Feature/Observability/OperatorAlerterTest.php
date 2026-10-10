<?php

declare(strict_types=1);

use App\Enums\OperatorAlertType;
use App\Notifications\OperatorAlertNotification;
use App\Services\Observability\OperatorAlerter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Tests\Support\FailingMailTransport;
use Tests\Support\UnreachableCacheStore;

uses(RefreshDatabase::class);

const ALERTER_OPERATOR_EMAIL = 'operacao@luxclin.test';

const ALERTER_DESCRIPTION = 'Clínica retida sem destinatário para o aviso de eliminação.';

function raiseRetentionAlert(string $target): void
{
    app(OperatorAlerter::class)->alert(OperatorAlertType::TrialClinicRetained, $target, ALERTER_DESCRIPTION, ['clinic_id' => $target]);
}

function refuseAlertMailDelivery(): void
{
    app('mail.manager')->extend(
        'failing',
        fn (array $config): TransportInterface => new FailingMailTransport('API key is invalid'),
    );

    config([
        'mail.default' => 'failing',
        'mail.mailers.failing' => ['transport' => 'failing'],
    ]);

    app('mail.manager')->forgetMailers();
}

it('loga como erro e manda ao operador configurado um e-mail por alvo dentro da janela', function (): void {
    config(['billing.operator_alert_email' => ALERTER_OPERATOR_EMAIL]);
    Notification::fake();
    Log::spy();

    raiseRetentionAlert('clinica-a');
    raiseRetentionAlert('clinica-a');
    raiseRetentionAlert('clinica-b');

    Notification::assertSentOnDemandTimes(OperatorAlertNotification::class, 2);
    Notification::assertSentOnDemand(
        OperatorAlertNotification::class,
        fn (OperatorAlertNotification $notification, array $channels, AnonymousNotifiable $notifiable): bool => $notifiable->routes === ['mail' => ALERTER_OPERATOR_EMAIL],
    );
    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => $message === ALERTER_DESCRIPTION && $context['clinic_id'] === 'clinica-b');
});

it('manda ao operador o e-mail em português, sem a saudação e a despedida em inglês do template padrão', function (): void {
    $html = (string) (new OperatorAlertNotification(OperatorAlertType::TrialClinicRetained, ALERTER_DESCRIPTION, ['clinic_id' => 'clinica-a']))
        ->toMail()
        ->render();

    expect($html)->toContain('Olá!')
        ->and($html)->not->toContain('Hello!')
        ->and($html)->not->toContain('Regards,');
});

it('sem e-mail do operador configurado, o alerta sai só no log de erro', function (): void {
    config(['billing.operator_alert_email' => null]);
    Notification::fake();
    Log::spy();

    raiseRetentionAlert('clinica-a');

    Notification::assertNothingSent();
    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => $message === ALERTER_DESCRIPTION && $context['clinic_id'] === 'clinica-a');
});

it('não deixa a falha do próprio alerta chegar a quem o disparou, e o alerta fica no log', function (Closure $breakAlert): void {
    config(['billing.operator_alert_email' => ALERTER_OPERATOR_EMAIL]);
    $breakAlert();
    Log::spy();

    expect(fn () => raiseRetentionAlert('clinica-a'))->not->toThrow(Throwable::class);

    Log::shouldHaveReceived('error')->withArgs(fn (string $message): bool => $message === ALERTER_DESCRIPTION);
})->with([
    'cache da janela fora do ar' => [fn () => Cache::swap(new UnreachableCacheStore)],
    'e-mail recusado no despacho' => [fn () => refuseAlertMailDelivery()],
]);
