<?php

declare(strict_types=1);

namespace Ci\Sharding;

use InvalidArgumentException;
use JsonException;
use RuntimeException;

final readonly class ShardPlan
{
    /**
     * @param  list<Shard>  $shards
     */
    public function __construct(public array $shards) {}

    public static function fromJsonFile(string $path): self
    {
        $contents = @file_get_contents($path);

        if ($contents === false) {
            throw new RuntimeException("Plano de fatias ilegível: {$path}.");
        }

        try {
            $decoded = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException("Plano de fatias com JSON inválido: {$path}.", previous: $exception);
        }

        if (! is_array($decoded) || ! is_array($decoded['shards'] ?? null)) {
            throw new RuntimeException("Plano de fatias sem a lista de fatias: {$path}.");
        }

        $shards = [];

        foreach ($decoded['shards'] as $shard) {
            if (! self::isShard($shard)) {
                throw new RuntimeException("Plano de fatias com fatia malformada: {$path}.");
            }

            $shards[] = new Shard($shard['number'], (float) $shard['weight'], $shard['files']);
        }

        return new self($shards);
    }

    private static function isShard(mixed $shard): bool
    {
        return is_array($shard)
            && is_int($shard['number'] ?? null)
            && is_numeric($shard['weight'] ?? null)
            && is_array($shard['files'] ?? null)
            && array_is_list($shard['files'])
            && array_filter($shard['files'], 'is_string') === $shard['files'];
    }

    public function shard(int $number): Shard
    {
        foreach ($this->shards as $shard) {
            if ($shard->number === $number) {
                return $shard;
            }
        }

        throw new InvalidArgumentException(
            'O plano tem as fatias 1 a '.count($this->shards).", não a {$number}.",
        );
    }

    public function toJson(): string
    {
        $shards = array_map(fn (Shard $shard): array => [
            'number' => $shard->number,
            'weight' => round($shard->weight, 3),
            'files' => $shard->files,
        ], $this->shards);

        return json_encode(
            ['shards' => $shards],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
        )."\n";
    }
}
