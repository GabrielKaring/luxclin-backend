<?php

declare(strict_types=1);

use App\Services\Observability\PiiScrubber;
use Illuminate\Support\Facades\Log;

use function Illuminate\Support\now;

const TRACED_PATIENT_NAME = 'Mariana Teixeira';

const TRUNCATED_TRACED_NAME = 'Mariana Teix';

/**
 * @param  Closure(Throwable): mixed  $report
 */
function reportWithTraceArguments(Closure $call, Closure $report): mixed
{
    $previous = [
        'zend.exception_ignore_args' => ini_set('zend.exception_ignore_args', '0'),
        'zend.exception_string_param_max_len' => ini_set('zend.exception_string_param_max_len', '15'),
    ];

    try {
        $call();
    } catch (Throwable $exception) {
        return $report($exception);
    } finally {
        foreach ($previous as $directive => $value) {
            ini_set($directive, (string) $value);
        }
    }

    throw new LogicException('a chamada deveria ter lançado uma exceção.');
}

/**
 * @return list<string>
 */
function traceLines(string $report): array
{
    preg_match_all('/^#\d+ .*$/m', $report, $matches);

    return $matches[0];
}

it('não deixa no relatório do job falho o argumento de um frame de função com namespace', function (): void {
    $lines = traceLines(reportWithTraceArguments(
        fn (): mixed => now(TRACED_PATIENT_NAME),
        PiiScrubber::throwableReport(...),
    ));

    expect(implode("\n", $lines))
        ->toContain('Illuminate\\Support\\now(')
        ->not->toContain(TRUNCATED_TRACED_NAME);
});

it('não deixa no relatório do job falho o argumento de um frame de método de classe anônima', function (): void {
    $patients = new class
    {
        public function register(string $name): void
        {
            throw new RuntimeException('falha ao cadastrar');
        }
    };

    $report = reportWithTraceArguments(
        fn () => $patients->register(TRACED_PATIENT_NAME),
        PiiScrubber::throwableReport(...),
    );

    expect($report)
        ->toContain('class@anonymous')
        ->not->toContain(TRUNCATED_TRACED_NAME);
});

it('não grava no log filtrado o argumento de um frame do trace da exceção registrada no contexto', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'log');
    config([
        'logging.default' => 'json',
        'logging.channels.json.handler_with.stream' => $path,
    ]);
    Log::forgetChannel('json');

    $register = function (string $name): void {
        throw new RuntimeException('falha ao cadastrar');
    };

    reportWithTraceArguments(
        fn () => $register(TRACED_PATIENT_NAME),
        fn (Throwable $exception) => Log::error('cadastro falhou', ['exception' => $exception]),
    );

    $written = (string) file_get_contents($path);
    unlink($path);

    expect($written)
        ->toContain('falha ao cadastrar')
        ->toContain('{closure')
        ->not->toContain(TRUNCATED_TRACED_NAME);
});
