<?php

declare(strict_types=1);

namespace Ci\Support;

// O Pest gera a classe a partir do caminho do arquivo (tests/Feature/FooTest.php → P\Tests\Feature\FooTest);
// a classe PHPUnit escrita à mão segue o PSR-4 de Tests\ → tests/.
final class TestClassFile
{
    private const PEST_CLASS_PREFIX = 'P\\';

    public static function path(string $class): string
    {
        if (str_starts_with($class, self::PEST_CLASS_PREFIX)) {
            $class = substr($class, strlen(self::PEST_CLASS_PREFIX));
        }

        return lcfirst(str_replace('\\', '/', $class)).'.php';
    }
}
