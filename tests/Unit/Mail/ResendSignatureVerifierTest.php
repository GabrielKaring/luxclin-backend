<?php

declare(strict_types=1);

use App\Enums\WebhookSignatureVerdict;
use App\Services\Mail\ResendSignatureVerifier;

function verifySignedPayload(string $secret, string $eventId = 'msg_1', string $payload = '{"type":"email.bounced"}'): WebhookSignatureVerdict
{
    config(['services.resend.webhook_secret' => $secret]);

    $timestamp = (string) now()->getTimestamp();
    $key = base64_decode(substr($secret, strlen('whsec_')), true) ?: '';
    $digest = base64_encode(hash_hmac('sha256', $eventId.'.'.$timestamp.'.'.$payload, $key, true));

    return app(ResendSignatureVerifier::class)->verify($eventId, $timestamp, 'v1,'.$digest, $payload);
}

it('aceita como válido o segredo bem formado, prefixo e corpo em base64 não vazio', function (): void {
    expect(verifySignedPayload('whsec_'.base64_encode('chave-valida')))
        ->toBe(WebhookSignatureVerdict::Valid);
});

it('classifica como malformado o segredo que não começa com o prefixo esperado', function (): void {
    expect(verifySignedPayload(base64_encode('chave-valida')))
        ->toBe(WebhookSignatureVerdict::SecretMalformed);
});

it('classifica como malformado o segredo cujo corpo não decodifica em base64', function (): void {
    expect(verifySignedPayload('whsec_isto não é base64!!'))
        ->toBe(WebhookSignatureVerdict::SecretMalformed);
});

it('classifica como malformado o segredo cujo corpo decodifica em vazio', function (): void {
    expect(verifySignedPayload('whsec_'))
        ->toBe(WebhookSignatureVerdict::SecretMalformed);
});

it('classifica como ausente o segredo vazio, distinto do malformado', function (): void {
    config(['services.resend.webhook_secret' => '']);

    $verdict = app(ResendSignatureVerifier::class)->verify('msg_1', (string) now()->getTimestamp(), 'v1,x', '{}');

    expect($verdict)->toBe(WebhookSignatureVerdict::SecretMissing);
});
