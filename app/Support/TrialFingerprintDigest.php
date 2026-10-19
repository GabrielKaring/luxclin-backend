<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\TrialFingerprintKind;

class TrialFingerprintDigest
{
    private const GMAIL_DOMAIN = 'gmail.com';

    private const GMAIL_DOMAINS = [self::GMAIL_DOMAIN, 'googlemail.com'];

    public static function of(TrialFingerprintKind $kind, string $value): string
    {
        $normalized = match ($kind) {
            TrialFingerprintKind::Email => self::normalizeEmail($value),
            TrialFingerprintKind::Document => Cnpj::normalize($value),
        };

        return hash_hmac('sha256', $kind->value.':'.$normalized, (string) config('trial.fingerprint_key'));
    }

    private static function normalizeEmail(string $email): string
    {
        $address = mb_strtolower(trim($email));
        $at = mb_strrpos($address, '@');

        if ($at === false || $at === 0) {
            return $address;
        }

        $local = mb_substr($address, 0, $at);
        $domain = mb_substr($address, $at + 1);
        $plus = mb_strpos($local, '+');

        if ($plus !== false && $plus > 0) {
            $local = mb_substr($local, 0, $plus);
        }

        if (in_array($domain, self::GMAIL_DOMAINS, true)) {
            $local = str_replace('.', '', $local);
            $domain = self::GMAIL_DOMAIN;
        }

        return $local.'@'.$domain;
    }
}
