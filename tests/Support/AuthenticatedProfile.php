<?php

declare(strict_types=1);

namespace Tests\Support;

use Tests\TestCase;

final class AuthenticatedProfile
{
    /**
     * As requisições de um mesmo teste compartilham o container, e o guard do Passport guarda o
     * usuário já resolvido. Sem descartá-lo, uma segunda checagem responderia pela memória e diria
     * que o token continua bom mesmo depois de revogado no banco.
     */
    public static function statusFor(TestCase $test, string $accessToken): int
    {
        app('auth')->forgetGuards();

        return $test->withToken($accessToken)->getJson('/api/v1/me')->getStatusCode();
    }
}
