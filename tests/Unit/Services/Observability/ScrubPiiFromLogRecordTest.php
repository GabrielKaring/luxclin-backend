<?php

declare(strict_types=1);

use App\Services\Observability\ScrubPiiFromLogRecord;
use Monolog\Level;
use Monolog\LogRecord;

function scrubbedLogRecord(string $message, array $context = [], array $extra = []): LogRecord
{
    $record = new LogRecord(
        datetime: new DateTimeImmutable('2026-09-11T10:00:00+00:00'),
        channel: 'test',
        level: Level::Warning,
        message: $message,
        context: $context,
        extra: $extra,
    );

    return (new ScrubPiiFromLogRecord)($record);
}

it('filtra message, context e extra ao mesmo tempo', function (): void {
    $scrubbed = scrubbedLogRecord(
        'contato jose@x.com',
        context: ['email' => 'jose@x.com'],
        extra: ['user_ip' => '10.0.0.1'],
    );

    expect($scrubbed->message)->toBe('contato [filtrado]')
        ->and($scrubbed->context)->toBe(['email' => '[filtrado]'])
        ->and($scrubbed->extra)->toBe(['user_ip' => '[filtrado]']);
});

it('descreve uma exceção no contexto em vez de reduzi-la só à mensagem', function (): void {
    $scrubbed = scrubbedLogRecord('erro', context: [
        'exception' => new RuntimeException('falha jose@x.com'),
    ]);

    expect($scrubbed->context['exception'])
        ->toHaveKeys(['class', 'message', 'origin', 'trace'])
        ->and($scrubbed->context['exception']['message'])->toBe('falha [filtrado]');
});

it('preserva channel, level e datetime do registro original', function (): void {
    $scrubbed = scrubbedLogRecord('mensagem qualquer');

    expect($scrubbed->channel)->toBe('test')
        ->and($scrubbed->level)->toBe(Level::Warning)
        ->and($scrubbed->datetime->format('c'))->toBe('2026-09-11T10:00:00+00:00');
});
