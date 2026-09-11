<?php

declare(strict_types=1);

use App\Services\Observability\ScrubPiiFromLogRecord;
use Illuminate\Log\Context\ContextLogProcessor;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Monolog\Formatter\JsonFormatter;
use Monolog\Formatter\LineFormatter;
use Monolog\Processor\PsrLogMessageProcessor;

it('resolve o canal json com o JsonFormatter e os dois processors de pii declarados nessa ordem', function (): void {
    $channel = Log::channel('json');

    expect($channel->getLogger()->getHandlers()[0]->getFormatter())->toBeInstanceOf(JsonFormatter::class);

    $processors = array_values(array_filter(
        $channel->getLogger()->getProcessors(),
        fn (object $processor): bool => ! $processor instanceof ContextLogProcessor,
    ));

    expect($processors[0])->toBeInstanceOf(ScrubPiiFromLogRecord::class)
        ->and($processors[1])->toBeInstanceOf(PsrLogMessageProcessor::class);
});

it('resolve o canal stderr com o LineFormatter padrão quando LOG_STDERR_FORMATTER não vem da env', function (): void {
    $handler = Log::channel('stderr')->getLogger()->getHandlers()[0];

    expect($handler->getFormatter())
        ->toBeInstanceOf(LineFormatter::class)
        ->not->toBeInstanceOf(JsonFormatter::class);
});

it('deixa o canal stderr assumir o formatter apontado por LOG_STDERR_FORMATTER quando a config o define', function (): void {
    config(['logging.channels.stderr.formatter' => JsonFormatter::class]);
    app('log')->forgetChannel('stderr');

    $handler = Log::channel('stderr')->getLogger()->getHandlers()[0];

    expect($handler->getFormatter())->toBeInstanceOf(JsonFormatter::class);
});

it('usa warning como piso do canal sentry_logs quando a env não define SENTRY_LOG_LEVEL', function (): void {
    expect(config('logging.channels.sentry_logs.level'))->toBe('warning');
});

it('filtra pii de Context e do placeholder interpolado mesmo atravessando o stack json,sentry_logs', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'log');
    config(['logging.channels.json.handler_with.stream' => $path]);

    Context::add('email', 'paciente@exemplo.com');

    Log::stack(['json', 'sentry_logs'])->warning('contato: {email}', ['email' => 'paciente@exemplo.com']);

    Context::flush();

    $written = file_get_contents($path);
    unlink($path);

    expect($written)
        ->not->toContain('paciente@exemplo.com')
        ->toContain('contato: [filtrado]');
});
