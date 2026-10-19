<?php

declare(strict_types=1);

use Ci\Console\Arguments;
use Ci\Console\OutputFile;
use Ci\Sharding\ShardConfigWriter;
use Ci\Sharding\ShardPlan;
use Ci\Sharding\ShardPlanner;
use Ci\Sharding\ShardRunCheck;
use Ci\Sharding\SlowestFilesReport;
use Ci\Sharding\TestCountEstimator;
use Ci\Sharding\TestFileLocator;
use Ci\Sharding\TestWeights;

require dirname(__DIR__, 2).'/vendor/autoload.php';

const USAGE = <<<'TXT'
Uso:
  php scripts/ci/shard.php plan --shards=<n> --output=<plano.json> [--weights=<pesos.json>] [--configuration=phpunit.xml]
  php scripts/ci/shard.php config --plan=<plano.json> --shard=<n> --output=<phpunit.shard.xml> [--configuration=phpunit.xml]
  php scripts/ci/shard.php weights --output=<pesos.json> <log-teamcity>...
  php scripts/ci/shard.php verify [--configuration=phpunit.xml] <log-teamcity>...
  php scripts/ci/shard.php slowest --top=<n> <log-teamcity>...

TXT;

$arguments = Arguments::parse($argv);
$configuration = $arguments->option('configuration') ?? 'phpunit.xml';

try {
    switch ($arguments->command) {
        case 'plan':
            $shardCount = $arguments->positiveIntOption('shards');
            $output = $arguments->requiredOption('output');
            $weightsPath = $arguments->option('weights');
            $hasWeights = $weightsPath !== null && is_file($weightsPath);
            $weights = $hasWeights ? TestWeights::fromJsonFile($weightsPath) : TestWeights::none();
            fwrite(STDOUT, $hasWeights
                ? "Pesos medidos de {$weightsPath}; arquivo sem medição pesa pela contagem estimada de testes.\n"
                : "Sem arquivo de pesos: o peso de cada arquivo é a contagem estimada de testes.\n");

            $files = (new TestFileLocator($configuration))->locate();
            $plan = (new ShardPlanner)->plan(
                $weights->forFiles($files, new TestCountEstimator(dirname($configuration))),
                $shardCount,
            );

            OutputFile::write($output, $plan->toJson());

            fwrite(STDOUT, sprintf("%d arquivos de teste em %d fatias:\n", count($files), count($plan->shards)));
            foreach ($plan->shards as $shard) {
                fwrite(STDOUT, sprintf("  fatia %d: %3d arquivos, peso %.3f\n", $shard->number, count($shard->files), $shard->weight));
            }
            break;

        case 'config':
            $shard = ShardPlan::fromJsonFile($arguments->requiredOption('plan'))->shard($arguments->positiveIntOption('shard'));
            $output = $arguments->requiredOption('output');
            (new ShardConfigWriter)->write($configuration, "Shard {$shard->number}", $shard->files, $output);

            fwrite(STDOUT, sprintf("Fatia %d: %d arquivos em %s.\n", $shard->number, count($shard->files), $output));
            break;

        case 'weights':
            if ($arguments->positionals === []) {
                throw new InvalidArgumentException('Informe ao menos um log TeamCity.');
            }

            $output = $arguments->requiredOption('output');
            OutputFile::write($output, TestWeights::fromTeamCityLogs($arguments->positionals)->toJson());

            fwrite(STDOUT, sprintf("Pesos de %d logs TeamCity em %s.\n", count($arguments->positionals), $output));
            break;

        case 'verify':
            if ($arguments->positionals === []) {
                throw new InvalidArgumentException('Informe ao menos um log TeamCity.');
            }

            $files = (new TestFileLocator($configuration))->locate();
            $check = ShardRunCheck::of($files, $arguments->positionals);

            if (! $check->passes()) {
                if ($check->missing !== []) {
                    fwrite(STDERR, sprintf("::error::%d arquivos de teste não rodaram em nenhuma fatia:\n", count($check->missing)));
                    foreach ($check->missing as $file) {
                        fwrite(STDERR, "  {$file}\n");
                    }
                }

                if ($check->duplicated !== []) {
                    fwrite(STDERR, sprintf("::error::%d arquivos de teste rodaram em mais de uma fatia:\n", count($check->duplicated)));
                    foreach ($check->duplicated as $file => $logs) {
                        fwrite(STDERR, sprintf("  %s (%s)\n", $file, implode(', ', $logs)));
                    }
                }

                exit(1);
            }

            fwrite(STDOUT, sprintf("%d arquivos de teste, cada um em exatamente um dos %d logs TeamCity.\n", count($files), count($arguments->positionals)));
            break;

        case 'slowest':
            if ($arguments->positionals === []) {
                throw new InvalidArgumentException('Informe ao menos um log TeamCity.');
            }

            fwrite(STDOUT, (new SlowestFilesReport)->markdown($arguments->positionals, $arguments->positiveIntOption('top')));
            break;

        default:
            fwrite(STDERR, USAGE);
            exit(2);
    }
} catch (InvalidArgumentException|RuntimeException $exception) {
    fwrite(STDERR, $exception->getMessage()."\n\n".USAGE);
    exit(1);
}
