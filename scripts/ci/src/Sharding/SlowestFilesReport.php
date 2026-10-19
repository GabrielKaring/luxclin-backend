<?php

declare(strict_types=1);

namespace Ci\Sharding;

final class SlowestFilesReport
{
    /**
     * @param  list<string>  $logs
     */
    public function markdown(array $logs, int $top): string
    {
        $parser = new TeamCityLog;
        $seconds = [];
        $tests = [];

        foreach ($logs as $log) {
            foreach ($parser->timingsByFile($log) as $file => $timing) {
                $seconds[$file] = ($seconds[$file] ?? 0.0) + $timing['seconds'];
                $tests[$file] = ($tests[$file] ?? 0) + $timing['tests'];
            }
        }

        if ($seconds === []) {
            return "### Nenhum teste concluído no log\n";
        }

        uksort($seconds, fn (string $a, string $b): int => [$seconds[$b], $a] <=> [$seconds[$a], $b]);

        $lines = [
            sprintf('### Os %d arquivos de teste mais lentos', min($top, count($seconds))),
            '',
            sprintf(
                'Soma das durações: **%.2f s** em %d testes de %d arquivos. A duração do TeamCity começa depois do `setUp`: não inclui o boot nem o `RefreshDatabase`.',
                array_sum($seconds),
                array_sum($tests),
                count($seconds),
            ),
            '',
            '| # | Arquivo | Testes | Segundos |',
            '|---:|---|---:|---:|',
        ];

        $position = 0;

        foreach (array_slice($seconds, 0, $top, true) as $file => $duration) {
            $lines[] = sprintf('| %d | `%s` | %d | %.2f |', ++$position, $file, $tests[$file], $duration);
        }

        return implode("\n", $lines)."\n";
    }
}
