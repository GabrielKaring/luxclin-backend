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

dataset('rotinas agendadas', [
    'ml:build-features' => ['ml:build-features', '10 3 * * *', 'ml-build-features', 'A materialização da feature store falhou.'],
    'clinic:process-trials' => ['clinic:process-trials', '0 4 * * *', 'clinic-process-trials', 'A rotina do teste gratuito falhou.'],
    'billing:reconcile' => ['billing:reconcile', '5 4 * * *', 'billing-reconcile', 'A reconciliação diária com o gateway de pagamento falhou.'],
    'billing:process' => ['billing:process', '15 4 * * *', 'billing-process', 'A rotina da régua de acesso por assinatura falhou.'],
    'clinic:discard-expired-registrations' => ['clinic:discard-expired-registrations', '30 4 * * *', 'clinic-discard-expired-registrations', 'O descarte das intenções de cadastro vencidas falhou.'],
    'portal:discard-expired-registrations' => ['portal:discard-expired-registrations', '35 4 * * *', 'portal-discard-expired-registrations', 'O descarte das intenções de autocadastro do portal vencidas falhou.'],
]);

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

it('com o Sentry ativo, a execução bem-sucedida manda check-in em andamento e depois ok com o slug da rotina', function (string $command, string $expression, string $slug): void {
    $sent = captureCheckIns('https://public@sentry.invalid/1');
    app(ConsoleSchedulingIntegration::class)->boot();
    Log::spy();

    runRoutineCallbacks(scheduledRoutine($command), 0);

    expect($sent->getArrayCopy())->toBe([[$slug, 'in_progress'], [$slug, 'ok']]);
    Log::shouldNotHaveReceived('error');
})->with('rotinas agendadas');

it('com o Sentry ativo, a execução que falha manda check-in de erro e mantém o log de erro da rotina', function (string $command, string $expression, string $slug, string $failureMessage): void {
    $sent = captureCheckIns('https://public@sentry.invalid/1');
    app(ConsoleSchedulingIntegration::class)->boot();
    Log::spy();

    runRoutineCallbacks(scheduledRoutine($command), 1);

    expect($sent->getArrayCopy())->toBe([[$slug, 'in_progress'], [$slug, 'error']]);
    Log::shouldHaveReceived('error')->once()->with($failureMessage);
})->with('rotinas agendadas');

it('sem DSN, a rotina executa os callbacks e nenhum check-in é enviado', function (string $command, string $expression, string $slug, string $failureMessage): void {
    expect(config('sentry.dsn'))->toBeEmpty();

    $sent = captureCheckIns(null);
    Log::spy();

    runRoutineCallbacks(scheduledRoutine($command), 1);

    expect($sent->getArrayCopy())->toBe([]);
    Log::shouldHaveReceived('error')->once()->with($failureMessage);
})->with('rotinas agendadas');
