<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

final class ProcedureFeatureKey
{
    private const PREFIX = 'procedure';

    private const COUNT_SUFFIX = '_count_lifetime';


    public static function count(string $procedureId): string
    {
        return self::prefixed($procedureId).self::COUNT_SUFFIX;
    }

    public static function daysSinceLast(string $procedureId): string
    {
        return self::prefixed($procedureId).'_days_since_last';
    }

    public static function procedureIdFromCount(string $key): ?string
    {
        $prefix = self::PREFIX.'_';

        if (! str_starts_with($key, $prefix) || ! str_ends_with($key, self::COUNT_SUFFIX)) {
            return null;
        }

        $id = substr($key, strlen($prefix), -strlen(self::COUNT_SUFFIX));

        return $id === '' ? null : $id;
    }

    public static function countKeyPattern(): string
    {
        return self::escapedForLike(self::PREFIX.'_').'%'.self::escapedForLike(self::COUNT_SUFFIX);
    }

    private static function escapedForLike(string $fragment): string
    {
        return str_replace(['\\', '_', '%'], ['\\\\', '\\_', '\\%'], $fragment);
    }

    private static function prefixed(string $procedureId): string
    {
        if (trim($procedureId) === '') {
            throw new InvalidArgumentException('Procedimento sem identificador não vira chave de feature.');
        }

        return self::PREFIX.'_'.$procedureId;
    }
}
