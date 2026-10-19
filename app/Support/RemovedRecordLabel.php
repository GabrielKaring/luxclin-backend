<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Procedure;
use App\Models\User;

class RemovedRecordLabel
{
    public const REMOVED_FROM_CATALOG = 'excluído do catálogo';

    public const DISMISSED = 'desligado';

    public static function of(?string $name, bool $isDeleted, string $mark): ?string
    {
        if ($name === null) {
            return null;
        }

        return $isDeleted ? "{$name} ({$mark})" : $name;
    }

    public static function procedure(?Procedure $procedure): ?string
    {
        return self::of($procedure?->name, (bool) $procedure?->trashed(), self::REMOVED_FROM_CATALOG);
    }

    public static function professional(?User $professional): ?string
    {
        return self::of($professional?->name, (bool) $professional?->trashed(), self::DISMISSED);
    }
}
