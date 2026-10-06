<?php

declare(strict_types=1);

use Ci\Affected\Selection;
use Ci\Affected\TestMap;
use Ci\Affected\TestSelector;
use Ci\Console\Arguments;
use Ci\Console\OutputFile;
use Ci\Sharding\Shard;
use Ci\Sharding\ShardConfigWriter;
use Ci\Sharding\TestFileLocator;

require dirname(__DIR__, 2).'/vendor/autoload.php';

const USAGE = <<<'TXT'
Uso:
  php scripts/ci/affected.php map --output=<mapa.json> [--root=<diretório>] <cobertura.cov>...
  php scripts/ci/affected.php select --map=<mapa.json> --changed=<arquivos.txt> --output=<phpunit.affected.xml> [--configuration=phpunit.xml]

TXT;

$arguments = Arguments::parse($argv);

try {
    switch ($arguments->command) {
        case 'map':
            if ($arguments->positionals === []) {
                throw new InvalidArgumentException('Informe ao menos um arquivo de cobertura .cov.');
            }

            $output = $arguments->requiredOption('output');
            $map = TestMap::fromCoverageFiles($arguments->positionals, $arguments->option('root') ?? (string) getcwd());
            OutputFile::write($output, $map->toJson());

            fwrite(STDOUT, sprintf("Mapa de %d arquivos cobertos em %s.\n", $map->fileCount(), $output));
            break;

        case 'select':
            $mapPath = $arguments->requiredOption('map');
            $changedPath = $arguments->requiredOption('changed');
            $output = $arguments->requiredOption('output');
            $configuration = $arguments->option('configuration') ?? 'phpunit.xml';
            $changed = @file($changedPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

            if ($changed === false) {
                throw new RuntimeException("Lista de arquivos alterados ilegível: {$changedPath}.");
            }

            $selection = is_file($mapPath)
                ? (new TestSelector(TestMap::fromJsonFile($mapPath), (new TestFileLocator($configuration))->locate()))
                    ->select(array_values(array_map('trim', $changed)))
                : Selection::fallback("sem mapa de testes em {$mapPath}");

            if ($selection->unmapped !== []) {
                fwrite(STDOUT, '::notice::Fora do mapa de testes: '.implode(', ', $selection->unmapped)."\n");
            }

            if ($selection->isFallback()) {
                if (is_file($output)) {
                    unlink($output);
                }

                fwrite(STDOUT, "::notice::Sem seleção de testes afetados: {$selection->fallbackReason}. A suíte em fatias cobre o PR.\n");
                break;
            }

            (new ShardConfigWriter)->write($configuration, new Shard(1, count($selection->tests), $selection->tests), $output);

            fwrite(STDOUT, sprintf("%d arquivos de teste afetados em %s:\n", count($selection->tests), $output));
            foreach ($selection->tests as $test) {
                fwrite(STDOUT, "  {$test}\n");
            }
            break;

        default:
            fwrite(STDERR, USAGE);
            exit(2);
    }
} catch (InvalidArgumentException|RuntimeException $exception) {
    fwrite(STDERR, $exception->getMessage()."\n\n".USAGE);
    exit(1);
}
