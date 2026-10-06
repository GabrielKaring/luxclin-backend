<?php

declare(strict_types=1);

namespace Ci\Affected;

use Ci\Support\TestClassFile;
use JsonException;
use RuntimeException;
use SebastianBergmann\CodeCoverage\CodeCoverage;

// Arquivo de código (relativo à raiz) → arquivos de teste que executaram alguma linha dele.
final readonly class TestMap
{
    /**
     * @param  array<string, list<string>>  $testsByFile
     */
    private function __construct(private array $testsByFile) {}

    /**
     * Os .cov são lidos um por vez: cada um passa de 50 MB desserializado.
     *
     * @param  list<string>  $coverageFiles
     */
    public static function fromCoverageFiles(array $coverageFiles, string $root): self
    {
        $prefix = rtrim($root, '/').'/';
        $tests = [];

        foreach ($coverageFiles as $coverageFile) {
            foreach (self::load($coverageFile)->getData(true)->lineCoverage() as $file => $lines) {
                if (! str_starts_with($file, $prefix)) {
                    continue;
                }

                $relative = substr($file, strlen($prefix));
                $tests[$relative] ??= [];

                foreach ($lines as $ids) {
                    foreach ($ids ?? [] as $id) {
                        $tests[$relative][$id] = true;
                    }
                }
            }
        }

        if ($tests === []) {
            throw new RuntimeException("Nenhum arquivo coberto está sob {$root}: os .cov vieram de outra raiz?");
        }

        $testsByFile = [];

        foreach ($tests as $file => $ids) {
            $testsByFile[$file] = self::testFiles(array_keys($ids));
        }

        ksort($testsByFile);

        return new self($testsByFile);
    }

    public static function fromJsonFile(string $path): self
    {
        $contents = @file_get_contents($path);

        if ($contents === false) {
            throw new RuntimeException("Mapa de testes ilegível: {$path}.");
        }

        try {
            $decoded = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException("Mapa de testes com JSON inválido: {$path}.", previous: $exception);
        }

        if (! is_array($decoded) || ! self::isMap($decoded)) {
            throw new RuntimeException("Mapa de testes não é um objeto arquivo → lista de testes: {$path}.");
        }

        return new self($decoded);
    }

    /**
     * @return list<string>
     */
    public function testsFor(string $file): array
    {
        return $this->testsByFile[$file] ?? [];
    }

    public function covers(string $file): bool
    {
        return isset($this->testsByFile[$file]);
    }

    public function fileCount(): int
    {
        return count($this->testsByFile);
    }

    public function toJson(): string
    {
        return json_encode($this->testsByFile, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }

    private static function load(string $coverageFile): CodeCoverage
    {
        $coverage = is_file($coverageFile) ? (static fn (): mixed => include $coverageFile)() : null;

        if (! $coverage instanceof CodeCoverage) {
            throw new RuntimeException("Cobertura PHP ilegível: {$coverageFile}.");
        }

        return $coverage;
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    private static function testFiles(array $ids): array
    {
        $files = [];

        foreach ($ids as $id) {
            $class = strstr($id, '::', true);

            if ($class !== false) {
                $files[TestClassFile::path($class)] = true;
            }
        }

        $files = array_keys($files);
        sort($files);

        return $files;
    }

    /**
     * @param  array<mixed>  $decoded
     */
    private static function isMap(array $decoded): bool
    {
        foreach ($decoded as $file => $tests) {
            if (! is_string($file) || ! is_array($tests) || ! array_is_list($tests)
                || array_filter($tests, 'is_string') !== $tests) {
                return false;
            }
        }

        return true;
    }
}
