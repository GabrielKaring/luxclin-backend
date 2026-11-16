<?php

declare(strict_types=1);

namespace App\Support;

class MailMarkdown
{
    public static function escape(string $text): string
    {
        $singleLine = (string) preg_replace('/\R/u', ' ', $text);

        return (string) preg_replace('/([\\\\`*_\[\]|])/', '\\\\$1', $singleLine);
    }

    public static function unescape(string $text): string
    {
        return (string) preg_replace('/\\\\([\\\\`*_\[\]|])/', '$1', $text);
    }
}
