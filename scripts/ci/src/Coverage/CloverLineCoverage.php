<?php

declare(strict_types=1);

namespace Ci\Coverage;

use RuntimeException;
use SimpleXMLElement;

// As métricas de projeto do Clover são as linhas executáveis e executadas que o --min do Pest compara.
final readonly class CloverLineCoverage
{
    private function __construct(
        public int $executableLines,
        public int $executedLines,
    ) {}

    public static function fromFile(string $path): self
    {
        $report = @simplexml_load_file($path);

        if (! $report instanceof SimpleXMLElement) {
            throw new RuntimeException("Relatório Clover ilegível: {$path}.");
        }

        $metrics = $report->xpath('/coverage/project/metrics')[0] ?? null;

        if ($metrics === null || ! isset($metrics['statements'], $metrics['coveredstatements'])) {
            throw new RuntimeException("Relatório Clover sem as métricas do projeto: {$path}.");
        }

        return new self((int) $metrics['statements'], (int) $metrics['coveredstatements']);
    }

    public function percentage(): float
    {
        if ($this->executableLines === 0) {
            return 100.0;
        }

        return $this->executedLines / $this->executableLines * 100;
    }

    public function meets(float $minimum): bool
    {
        return $this->percentage() >= $minimum;
    }
}
