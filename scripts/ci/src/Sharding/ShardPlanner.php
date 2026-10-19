<?php

declare(strict_types=1);

namespace Ci\Sharding;

use InvalidArgumentException;

// LPT: o arquivo mais pesado vai para a fatia mais leve até ali. Empate desfeito pelo caminho e pela
// fatia de menor número, para os mesmos pesos sempre darem o mesmo plano.
final class ShardPlanner
{
    /**
     * @param  array<string, float>  $weights
     */
    public function plan(array $weights, int $shardCount): ShardPlan
    {
        if ($shardCount < 1) {
            throw new InvalidArgumentException('O número de fatias precisa ser pelo menos 1.');
        }

        $files = array_keys($weights);
        usort($files, fn (string $a, string $b): int => [$weights[$b], $a] <=> [$weights[$a], $b]);

        $loads = array_fill(0, $shardCount, 0.0);
        $assigned = array_fill(0, $shardCount, []);

        foreach ($files as $file) {
            $lightest = array_keys($loads, min($loads), true)[0];
            $loads[$lightest] += $weights[$file];
            $assigned[$lightest][] = $file;
        }

        $shards = [];

        foreach ($assigned as $index => $shardFiles) {
            $shards[] = new Shard($index + 1, $loads[$index], $shardFiles);
        }

        return new ShardPlan($shards);
    }
}
