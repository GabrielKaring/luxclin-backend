<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;
use Sentry\ClientBuilder;
use Sentry\Event as SentryEvent;
use Sentry\Laravel\Features\ConsoleSchedulingIntegration;
use Sentry\SentrySdk;
use Sentry\State\Hub;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;

function scheduledRoutines(): array
{
    return [
        'ml:build-features' => ['ml:build-features', '10 3 * * *', 'ml-build-features', 'A materialização da feature store falhou.'],
        'clinic:process-trials' => ['clinic:process-trials', '0 4 * * *', 'clinic-process-trials', 'A rotina do teste gratuito falhou.'],
        'billing:reconcile' => ['billing:reconcile', '5 4 * * *', 'billing-reconcile', 'A reconciliação diária com o gateway de pagamento falhou.'],
        'billing:process' => ['billing:process', '15 4 * * *', 'billing-process', 'A rotina da régua de acesso por assinatura falhou.'],
        'clinic:discard-expired-registrations' => ['clinic:discard-expired-registrations', '30 4 * * *', 'clinic-discard-expired-registrations', 'O descarte das intenções de cadastro vencidas falhou.'],
        'portal:discard-expired-registrations' => ['portal:discard-expired-registrations', '35 4 * * *', 'portal-discard-expired-registrations', 'O descarte das intenções de autocadastro do portal vencidas falhou.'],
        'appointments:send-reminders' => ['appointments:send-reminders', '0 10 * * *', 'appointments-send-reminders', 'A rotina de lembretes de atendimento falhou.'],
        'clients:expire-exports' => ['clients:expire-exports', '20 * * * *', 'clients-expire-exports', 'A expiração das exportações de pacientes falhou.'],
        'clients:expire-imports' => ['clients:expire-imports', '40 * * * *', 'clients-expire-imports', 'A expiração das importações de pacientes falhou.'],
    ];
}

dataset('rotinas agendadas', fn (): array => scheduledRoutines());

function monitoredRoutines(): array
{
    return ['clinic:process-trials' => true];
}

dataset('rotinas com monitor de cron', fn (): array => array_intersect_key(scheduledRoutines(), monitoredRoutines()));

dataset('rotinas sem monitor de cron', fn (): array => array_diff_key(scheduledRoutines(), monitoredRoutines()));

function scheduledRoutine(string $command): ScheduledEvent
{
    $matches = array_values(array_filter(
        app(Schedule::class)->events(),
        fn (ScheduledEvent $event): bool => str_ends_with($event->command ?? '', " {$command}")
            || str_ends_with($event->command ?? '', "'{$command}'"),
    ));

    expect($matches)->toHaveCount(1);

    return $matches[0];
}

function captureCheckIns(?string $dsn): ArrayObject
{
    $sent = new ArrayObject;

    $transport = new class($sent) implements TransportInterface
    {
        public function __construct(private ArrayObject $sent) {}

        public function send(SentryEvent $event): Result
        {
            $checkIn = $event->getCheckIn();

            if ($checkIn !== null) {
                $this->sent->append([$checkIn->getMonitorSlug(), (string) $checkIn->getStatus()]);
            }

            return new Result(ResultStatus::success(), $event);
        }

        public function close(?int $timeout = null): Result
        {
            return new Result(ResultStatus::success());
        }
    };

    SentrySdk::setCurrentHub(new Hub(
        ClientBuilder::create(['dsn' => $dsn])->setTransport($transport)->getClient(),
    ));

    return $sent;
}

function runRoutineCallbacks(ScheduledEvent $event, int $exitCode): void
{
    $event->callBeforeCallbacks(app());
    $event->exitCode = $exitCode;
    $event->callAfterCallbacks(app());
}

beforeEach(function (): void {
    $this->previousHub = SentrySdk::getCurrentHub();
});

afterEach(function (): void {
    SentrySdk::setCurrentHub($this->previousHub);
});

it('mantém horário, sem sobreposição e servidor único da rotina', function (string $command, string $expression): void {
    $event = scheduledRoutine($command);

    expect($event->expression)->toBe($expression)
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->onOneServer)->toBeTrue();
})->with('rotinas agendadas');

it('roda o lembrete de atendimento às 10h de São Paulo', function (): void {
    $event = scheduledRoutine('appointments:send-reminders');

    expect($event->expression)->toBe('0 10 * * *')
        ->and($event->timezone)->toBe('America/Sao_Paulo');
});

it('com o Sentry ativo, a execução bem-sucedida da rotina monitorada manda check-in em andamento e depois ok', function (string $command, string $expression, string $slug): void {
    $sent = captureCheckIns('https://public@sentry.invalid/1');
    app(ConsoleSchedulingIntegration::class)->boot();
    Log::spy();

    runRoutineCallbacks(scheduledRoutine($command), 0);

    expect($sent->getArrayCopy())->toBe([[$slug, 'in_progress'], [$slug, 'ok']]);
    Log::shouldNotHaveReceived('error');
})->with('rotinas com monitor de cron');

it('com o Sentry ativo, a falha da rotina monitorada registra o log de erro antes do check-in de erro', function (string $command, string $expression, string $slug, string $failureMessage): void {
    $sent = captureCheckIns('https://public@sentry.invalid/1');
    app(ConsoleSchedulingIntegration::class)->boot();
    Log::shouldReceive('error')->once()->with($failureMessage)
        ->andReturnUsing(fn () => $sent->append('log'));

    runRoutineCallbacks(scheduledRoutine($command), 1);

    expect($sent->getArrayCopy())->toBe([[$slug, 'in_progress'], 'log', [$slug, 'error']]);
})->with('rotinas com monitor de cron');

it('com o Sentry ativo, a rotina sem monitor não manda check-in e mantém o log de erro da falha', function (string $command, string $expression, string $slug, string $failureMessage): void {
    $sent = captureCheckIns('https://public@sentry.invalid/1');
    app(ConsoleSchedulingIntegration::class)->boot();
    Log::spy();

    runRoutineCallbacks(scheduledRoutine($command), 1);

    expect($sent->getArrayCopy())->toBe([]);
    Log::shouldHaveReceived('error')->once()->with($failureMessage);
})->with('rotinas sem monitor de cron');

it('sem DSN, a falha do teste gratuito mantém o log de erro e nenhum check-in é enviado', function (): void {
    expect(config('sentry.dsn'))->toBeEmpty();

    $sent = captureCheckIns(null);
    Log::spy();

    runRoutineCallbacks(scheduledRoutine('clinic:process-trials'), 1);

    expect($sent->getArrayCopy())->toBe([]);
    Log::shouldHaveReceived('error')->once()->with('A rotina do teste gratuito falhou.');
});
