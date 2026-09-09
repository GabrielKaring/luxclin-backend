<?php

declare(strict_types=1);

namespace App\Support;


class Credential
{
    public static function fingerprint(string $credential): string
    {
        return hash_hmac('sha256', $credential, (string) config('app.key'));
    }
}
