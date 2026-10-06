<?php

declare(strict_types=1);

namespace Ci\Console;

use RuntimeException;

final class OutputFile
{
    public static function write(string $path, string $contents): void
    {
        $directory = dirname($path);

        if (! is_dir($directory) && ! @mkdir($directory, 0777, true) && ! is_dir($directory)) {
            throw new RuntimeException("Não foi possível criar o diretório {$directory}.");
        }

        if (@file_put_contents($path, $contents) === false) {
            throw new RuntimeException("Não foi possível gravar {$path}.");
        }
    }
}
