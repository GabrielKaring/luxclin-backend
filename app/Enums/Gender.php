<?php

declare(strict_types=1);

namespace App\Enums;

use App\Support\TextKey;

enum Gender: string
{
    case Male = 'male';
    case Female = 'female';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Male => 'Masculino',
            self::Female => 'Feminino',
            self::Other => 'Outro',
        };
    }

    public static function fromSpreadsheet(string $value): ?self
    {
        return match (TextKey::of($value)) {
            'f', 'fem', 'feminino' => self::Female,
            'm', 'masc', 'masculino' => self::Male,
            'o', 'outro' => self::Other,
            default => null,
        };
    }
}
