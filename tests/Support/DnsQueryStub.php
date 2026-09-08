<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Resposta que a sobrecarga de `dns_get_record` em `App\Services\Mail`
 * devolve para o `DnsMxResolverTest`. Existe fora do teste para poder ser
 * referenciada pela função sobrecarregada, que precisa estar disponível antes
 * de qualquer teste rodar.
 */
class DnsQueryStub
{
    /** @var list<array<string, mixed>>|false */
    public static array|false $records = [];

    public static int $calls = 0;

    public static function reset(): void
    {
        self::$records = [];
        self::$calls = 0;
    }
}
