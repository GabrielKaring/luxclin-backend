<?php

declare(strict_types=1);

use App\Services\Observability\PiiScrubber;
use App\Services\Observability\SentryScrubber;
use Sentry\Logs\Log;
use Sentry\Logs\LogLevel;

function buildSentryLog(string $body, array $attributes = []): Log
{
    $log = new Log(microtime(true), 'trace-1', LogLevel::warn(), $body);

    foreach ($attributes as $key => $value) {
        $log->setAttribute($key, $value);
    }

    return $log;
}

function attributeValue(Log $log, string $key): mixed
{
    return $log->attributes()->get($key)?->getValue();
}

it('filtra o body do log', function (): void {
    $scrubbed = SentryScrubber::scrubLog(buildSentryLog('login de jose@x.com'));

    expect($scrubbed->getBody())->toBe('login de [filtrado]');
});

it('preserva os sete atributos do sdk byte a byte', function (): void {
    $sdkAttributes = [
        'sentry.environment' => 'production',
        'sentry.origin' => 'auto.http.laravel',
        'sentry.release' => '1.2.3',
        'sentry.sdk.name' => 'sentry.php.laravel',
        'sentry.sdk.version' => '4.27.0',
        'sentry.trace.parent_span_id' => 'abc123',
        'server.address' => '10.0.0.5',
    ];

    $scrubbed = SentryScrubber::scrubLog(buildSentryLog('body', $sdkAttributes));

    foreach ($sdkAttributes as $key => $value) {
        expect(attributeValue($scrubbed, $key))->toBe($value);
    }
});

it('filtra uma chave sensível para o valor redigido', function (): void {
    $scrubbed = SentryScrubber::scrubLog(buildSentryLog('body', ['email' => 'jose@x.com']));

    expect(attributeValue($scrubbed, 'email'))->toBe(PiiScrubber::REDACTED);
});

it('preserva um atributo escalar não sensível', function (): void {
    $scrubbed = SentryScrubber::scrubLog(buildSentryLog('body', ['count' => 3]));

    expect(attributeValue($scrubbed, 'count'))->toBe(3);
});

it('decodifica, filtra e recodifica um atributo string que é json válido', function (): void {
    $payload = json_encode(['email' => 'jose@x.com', 'ok' => true]);

    $scrubbed = SentryScrubber::scrubLog(buildSentryLog('body', ['payload' => $payload]));

    expect(attributeValue($scrubbed, 'payload'))->toBe(json_encode(['email' => PiiScrubber::REDACTED, 'ok' => true]));
});

it('filtra uma string que não é json como texto livre', function (): void {
    $scrubbed = SentryScrubber::scrubLog(buildSentryLog('body', ['not_json' => 'contato jose@x.com']));

    expect(attributeValue($scrubbed, 'not_json'))->toBe('contato [filtrado]');
});
