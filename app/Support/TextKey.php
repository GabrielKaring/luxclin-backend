<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Str;

final class TextKey
{
    public static function of(string $text): string
    {
        return Str::slug($text, '', 'en', []);
    }
}
