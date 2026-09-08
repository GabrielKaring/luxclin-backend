<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Enums\WebhookSignatureVerdict;
use Illuminate\Support\Carbon;

class ResendSignatureVerifier
{
    private const SECRET_PREFIX = 'whsec_';

    private const SUPPORTED_VERSION = 'v1';

    private const TOLERANCE_SECONDS = 300;

    public function verify(string $id, string $timestamp, string $signature, string $payload): WebhookSignatureVerdict
    {
        $secret = (string) config('services.resend.webhook_secret');

        if ($secret === '') {
            return WebhookSignatureVerdict::SecretMissing;
        }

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
