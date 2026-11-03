<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\Queue;
use WeakMap;

/**
 * Executa os lotes que o `Queue::fake` reteve como o worker os executaria: sem usuário autenticado, um por
 * vez e na ordem em que foram despachados. Não reproduz as tentativas nem o `retry_after` do worker real:
 * a falha de um lote sobe ao teste, que decide quando chamar o `failed()`.
 */
final class ClientImportWorker
{
    private static ?WeakMap $ran = null;

    public static function run(object $job): void
    {
        app('auth')->forgetGuards();

        self::ran()[$job] = true;

        app()->call([$job, 'handle']);
    }

    /**
     * @param  class-string  $jobClass
     */
    public static function drain(string $jobClass): int
    {
        $count = 0;

        while (($next = self::nextPending($jobClass)) !== null) {
            self::run($next);
            $count++;
        }

        return $count;
    }

    /**
     * @param  class-string  $jobClass
     */
    public static function nextPending(string $jobClass): ?object
    {
        return Queue::pushed($jobClass)->first(fn (object $job): bool => ! isset(self::ran()[$job]));
    }

    private static function ran(): WeakMap
    {
        return self::$ran ??= new WeakMap;
    }
}
