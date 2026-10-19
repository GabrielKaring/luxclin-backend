<?php

declare(strict_types=1);

namespace Ci\Coverage;

use RuntimeException;
use SimpleXMLElement;

// Linhas executáveis e executadas, as mesmas que o --min do Pest compara: do projeto inteiro, pelas métricas
// de projeto do Clover, ou só dos arquivos de um <source>, pela soma das métricas de cada arquivo.
final readonly class CloverLineCoverage
{
    /**
     * @param  list<string>  $sourceEntriesMissing
     */
    private function __construct(
        public int $executableLines,
        public int $executedLines,
        public array $sourceEntriesMissing = [],
    ) {}

    public static function fromFile(string $path): self
    {
        $metrics = self::load($path)->xpath('/coverage/project/metrics')[0] ?? null;

        if (! self::hasLineMetrics($metrics)) {
            throw new RuntimeException("Relatório Clover sem as métricas do projeto: {$path}.");
        }

        return new self((int) $metrics['statements'], (int) $metrics['coveredstatements']);
    }

    // Soma as métricas de cada arquivo do relatório que o <source> do phpunit xml inclui.
    public static function fromFileWithin(string $path, CoverageSource $source): self
    {
        $executable = 0;
        $executed = 0;
        $matchedFiles = 0;
        $reportedPaths = [];

        foreach (self::load($path)->xpath('//file') as $file) {
            $name = (string) $file['name'];
            $reportedPaths[] = $name;

            if (! $source->includes($name)) {
                continue;
            }

            $metrics = $file->xpath('metrics')[0] ?? null;

            if (! self::hasLineMetrics($metrics)) {
                throw new RuntimeException("Relatório Clover sem as métricas do arquivo {$name}: {$path}.");
            }

            $executable += (int) $metrics['statements'];
            $executed += (int) $metrics['coveredstatements'];
            $matchedFiles++;
        }

        if ($matchedFiles === 0) {
            throw new RuntimeException("Nenhum arquivo do relatório Clover {$path} está no <source> de {$source->configuration}.");
        }

        return new self($executable, $executed, $source->entriesMissingFrom($reportedPaths));
    }

    private static function load(string $path): SimpleXMLElement
    {
        $report = @simplexml_load_file($path);

        if (! $report instanceof SimpleXMLElement) {
            throw new RuntimeException("Relatório Clover ilegível: {$path}.");
        }

        return $report;
    }

    private static function hasLineMetrics(?SimpleXMLElement $metrics): bool
    {
        return $metrics !== null && isset($metrics['statements'], $metrics['coveredstatements']);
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
