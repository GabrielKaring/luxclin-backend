<?php

declare(strict_types=1);

namespace App\Support;

final class LikePattern
{
    public static function escape(string $fragment): string
    {
        return str_replace(['\\', '_', '%'], ['\\\\', '\\_', '\\%'], $fragment);
    }

    public static function contains(string $fragment): string
    {
        return '%'.self::escape($fragment).'%';
    }
}
