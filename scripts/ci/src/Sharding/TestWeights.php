<?php

declare(strict_types=1);

namespace Ci\Sharding;

use JsonException;
use RuntimeException;

final readonly class TestWeights
{
    /**
     * @param  array<string, float>  $secondsByFile
     */
    private function __construct(private array $secondsByFile) {}

    public static function none(): self
    {
        return new self([]);
    }

    public static function fromJsonFile(string $path): self
    {
        $contents = @file_get_contents($path);

        if ($contents === false) {
            throw new RuntimeException("Arquivo de pesos ilegível: {$path}.");
        }

        try {
            $decoded = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException("Arquivo de pesos com JSON inválido: {$path}.", previous: $exception);
        }

        if (! is_array($decoded)) {
            throw new RuntimeException("Arquivo de pesos não é um objeto caminho → segundos: {$path}.");
        }

        $seconds = [];

        foreach ($decoded as $file => $duration) {
            if (! is_string($file) || ! (is_int($duration) || is_float($duration))) {
                throw new RuntimeException("Arquivo de pesos não é um objeto caminho → segundos: {$path}.");
            }

            $seconds[$file] = (float) $duration;
        }

        return new self($seconds);
    }

    /**
     * @param  list<string>  $logs
     */
    public static function fromTeamCityLogs(array $logs): self
    {
        $parser = new TeamCityLog;
        $seconds = [];

        foreach ($logs as $log) {
            foreach ($parser->secondsByFile($log) as $file => $duration) {
                $seconds[$file] = ($seconds[$file] ?? 0.0) + $duration;
            }
        }

        ksort($seconds);

        return new self($seconds);
    }

    public function toJson(): string
    {
        return json_encode(
            array_map(fn (float $duration): float => round($duration, 3), $this->secondsByFile),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
        )."\n";
    }

    /**
     * Arquivo sem medição pesa a contagem estimada × a média de segundos por teste dos medidos, para os
     * dois pesos ficarem na mesma unidade; sem nenhuma medição, pesa a própria contagem.
     *
     * @param  list<string>  $files
     * @return array<string, float>
     */
    public function forFiles(array $files, TestCountEstimator $estimator): array
    {
        $counts = [];

        foreach ($files as $file) {
            $counts[$file] = $estimator->estimate($file);
        }

        $secondsPerTest = $this->secondsPerEstimatedTest($counts);
        $weights = [];

        foreach ($counts as $file => $count) {
            $weights[$file] = $this->secondsByFile[$file] ?? $count * $secondsPerTest;
        }

        return $weights;
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function secondsPerEstimatedTest(array $counts): float
    {
        $measured = array_intersect_key($counts, $this->secondsByFile);
        $measuredSeconds = array_sum(array_intersect_key($this->secondsByFile, $measured));
        $measuredCount = array_sum($measured);

        return $measuredCount > 0 && $measuredSeconds > 0 ? $measuredSeconds / $measuredCount : 1.0;
    }
}
