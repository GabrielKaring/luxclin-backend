<?php

declare(strict_types=1);

use Ci\Console\Arguments;
use Ci\Coverage\CloverLineCoverage;

require dirname(__DIR__, 2).'/vendor/autoload.php';

const USAGE = <<<'TXT'
Uso:
  php scripts/ci/coverage.php check <clover.xml> --min=<porcentagem>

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

    $coverage = CloverLineCoverage::fromFile($arguments->positionals[0]);
    $summary = sprintf(
        'Cobertura de linhas: %.2f%% (%d de %d linhas executáveis); piso %s%%.',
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
