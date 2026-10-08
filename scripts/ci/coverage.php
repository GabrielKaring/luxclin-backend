<?php

declare(strict_types=1);

use Ci\Console\Arguments;
use Ci\Coverage\CloverLineCoverage;
use Ci\Coverage\CoverageSource;

require dirname(__DIR__, 2).'/vendor/autoload.php';

const USAGE = <<<'TXT'
Uso:
  php scripts/ci/coverage.php check <clover.xml> --min=<porcentagem> [--source=<phpunit.xml>]

Com --source, mede só os arquivos do <source><include> daquele phpunit xml.

TXT;

$arguments = Arguments::parse($argv);

try {
    if ($arguments->command !== 'check' || count($arguments->positionals) !== 1) {
        fwrite(STDERR, USAGE);
        exit(2);
    }

    $minimum = $arguments->requiredOption('min');

    if (! is_numeric($minimum)) {
        throw new InvalidArgumentException("--min precisa ser numérico, recebeu '{$minimum}'.");
    }

    $source = $arguments->option('source');

    if ($source === '') {
        throw new InvalidArgumentException('--source precisa do caminho de um phpunit xml.');
    }

    if ($source === null) {
        $coverage = CloverLineCoverage::fromFile($arguments->positionals[0]);
        $scope = '';
    } else {
        $coverage = CloverLineCoverage::fromFileWithin($arguments->positionals[0], CoverageSource::fromConfiguration($source));
        $scope = " do recorte {$source}";
    }

    foreach ($coverage->sourceEntriesMissing as $entry) {
        fwrite(STDERR, "::warning::{$entry} está no <source> de {$source}, mas não aparece no relatório Clover.\n");
    }

    $summary = sprintf(
        'Cobertura de linhas%s: %.2f%% (%d de %d linhas executáveis); piso %s%%.',
        $scope,
        $coverage->percentage(),
        $coverage->executedLines,
        $coverage->executableLines,
        $minimum,
    );

    if (! $coverage->meets((float) $minimum)) {
        fwrite(STDERR, "{$summary} Abaixo do piso.\n");
        exit(1);
    }

    fwrite(STDOUT, "{$summary}\n");
} catch (InvalidArgumentException|RuntimeException $exception) {
    fwrite(STDERR, $exception->getMessage()."\n\n".USAGE);
    exit(1);
}
