<?php

declare(strict_types=1);

namespace App\Support;

class MailMarkdown
{
    public static function escape(string $text): string
    {
        $singleLine = trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', $text));

        $inline = (string) preg_replace('/([\\\\`*_\[\]|])/', '\\\\$1', $singleLine);

        $withoutBlockMarker = (string) preg_replace('/^([#+=-])/', '\\\\$1', $inline);

        return (string) preg_replace('/^(\d+)([.)])/', '$1\\\\$2', $withoutBlockMarker);
    }
}
