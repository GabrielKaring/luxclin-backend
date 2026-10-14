<?php

declare(strict_types=1);

namespace App\Services\Billing\AbacatePay;

use App\Enums\WebhookSignatureVerdict;

class AbacatePaySignatureVerifier
{
    // A chave do HMAC é pública: ele só prova que o corpo não mudou. Quem prova a origem é o segredo.
    public function verify(string $secret, string $signature, string $payload): WebhookSignatureVerdict
    {
        $expectedSecret = (string) config('services.abacatepay.webhook_secret');
        $publicKey = (string) config('services.abacatepay.webhook_public_key');

        if ($expectedSecret === '' || $publicKey === '') {
            return WebhookSignatureVerdict::SecretMissing;
        }

        if (! hash_equals($expectedSecret, $secret)) {
            return WebhookSignatureVerdict::Invalid;
        }

        $expectedSignature = base64_encode(hash_hmac('sha256', $payload, $publicKey, true));

        return $signature !== '' && hash_equals($expectedSignature, $signature)
            ? WebhookSignatureVerdict::Valid
            : WebhookSignatureVerdict::Invalid;
    }
}
