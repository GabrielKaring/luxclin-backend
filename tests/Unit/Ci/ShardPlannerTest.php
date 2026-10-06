<?php

declare(strict_types=1);

use Ci\Sharding\Shard;
use Ci\Sharding\ShardPlanner;

test('reparte pelo maior peso primeiro na fatia mais leve, com cada arquivo em exatamente uma fatia', function () {
    $weights = [
        'tests/FTest.php' => 2.0,
        'tests/ATest.php' => 7.0,
        'tests/DTest.php' => 3.0,
        'tests/BTest.php' => 5.0,
        'tests/ZeroTest.php' => 0.0,
        'tests/ETest.php' => 3.0,
        'tests/CTest.php' => 4.0,
    ];

    $plan = (new ShardPlanner)->plan($weights, 2);

    $files = array_merge(...array_map(fn (Shard $shard): array => $shard->files, $plan->shards));

    expect(array_map(fn (Shard $shard): array => [$shard->number, $shard->weight], $plan->shards))
        ->toBe([[1, 12.0], [2, 12.0]])
        ->and($files)->toHaveCount(count($weights))
        ->and($files)->toEqualCanonicalizing(array_keys($weights));
});

test('a mesma entrada gera o mesmo plano em qualquer ordem, com empate de peso desfeito pelo caminho', function () {
    $weights = ['tests/DTest.php' => 1.0, 'tests/BTest.php' => 1.0, 'tests/ATest.php' => 1.0, 'tests/CTest.php' => 1.0];
    $reversed = array_reverse($weights, true);

    $plan = (new ShardPlanner)->plan($weights, 2);

    expect(array_map(fn (Shard $shard): array => $shard->files, $plan->shards))
        ->toBe([['tests/ATest.php', 'tests/CTest.php'], ['tests/BTest.php', 'tests/DTest.php']])
        ->and($plan->toJson())->toBe((new ShardPlanner)->plan($reversed, 2)->toJson());
});
