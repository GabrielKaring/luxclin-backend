<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Enums\WebhookSignatureVerdict;
use Illuminate\Support\Carbon;

/**
 * Verifica a assinatura que o Resend põe nos webhooks, no esquema do Svix.
 *
 * São três cabeçalhos e o corpo **bruto**: o resumo é calculado sobre
 * `{id}.{timestamp}.{corpo}`, então reserializar o JSON muda bytes e invalida a
 * assinatura. A verificação vive aqui, e não no controller, para poder ser
 * exercitada sem rede e sem rota.
 */
class ResendSignatureVerifier
{
    /** Prefixo do segredo entregue pelo provedor; o material da chave vem depois dele. */
    private const SECRET_PREFIX = 'whsec_';

    /** Cada assinatura vem como `v1,<resumo em base64>`, e podem vir várias separadas por espaço. */
    private const SUPPORTED_VERSION = 'v1';

    /**
     * Janela de tolerância do carimbo de tempo. Sem ela, uma requisição legítima
     * capturada uma vez continua sendo aceita para sempre.
     */
    private const TOLERANCE_SECONDS = 300;

    public function verify(string $id, string $timestamp, string $signature, string $payload): WebhookSignatureVerdict
    {
        $secret = (string) config('services.resend.webhook_secret');

        if ($secret === '') {
            return WebhookSignatureVerdict::SecretMissing;
        }

        // Segredo colado sem o prefixo perderia os seis primeiros bytes da
        // chave em silêncio, e a recusa pareceria assinatura errada.
        if (! str_starts_with($secret, self::SECRET_PREFIX)) {
            return WebhookSignatureVerdict::SecretMalformed;
        }

        $key = base64_decode(substr($secret, strlen(self::SECRET_PREFIX)), true);

        if ($key === false || $key === '') {
            return WebhookSignatureVerdict::SecretMalformed;
        }

        if ($id === '' || $signature === '' || ! $this->withinTolerance($timestamp)) {
            return WebhookSignatureVerdict::Invalid;
        }

        $expected = base64_encode(hash_hmac('sha256', $id.'.'.$timestamp.'.'.$payload, $key, true));

        foreach (explode(' ', $signature) as $candidate) {
            [$version, $digest] = array_pad(explode(',', $candidate, 2), 2, '');

            if ($version === self::SUPPORTED_VERSION && hash_equals($expected, (string) $digest)) {
                return WebhookSignatureVerdict::Valid;
            }
        }

        return WebhookSignatureVerdict::Invalid;
    }

    private function withinTolerance(string $timestamp): bool
    {
        if (! ctype_digit($timestamp)) {
            return false;
        }

        return Carbon::createFromTimestampUTC((int) $timestamp)
            ->diffInSeconds(Carbon::now(), true) <= self::TOLERANCE_SECONDS;
    }
}
