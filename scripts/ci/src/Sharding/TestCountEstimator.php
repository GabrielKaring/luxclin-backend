<?php

declare(strict_types=1);

namespace Ci\Sharding;

use RuntimeException;

// Não expande datasets: a estimativa só ordena os arquivos, e nunca fica abaixo de 1.
final readonly class TestCountEstimator
{
    private const TEST_DECLARATION = '/(?<![\w>$:])(?:it|test)\s*\(|\bfunction\s+test\w*\s*\(/';

    public function __construct(private string $root) {}

    public function estimate(string $file): int
    {
        $source = @file_get_contents($this->root.'/'.$file);

        if ($source === false) {
            throw new RuntimeException("Arquivo de teste ilegível: {$file}.");
        }

        return max(1, preg_match_all(self::TEST_DECLARATION, $source));
    }
}
