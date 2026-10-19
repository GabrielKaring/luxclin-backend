<?php

declare(strict_types=1);

namespace App\Enums;

enum ClientDocumentCategory: string
{
    case Consent = 'consent';
    case Exam = 'exam';
    case Prescription = 'prescription';
    case Other = 'other';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public function label(): string
    {
        return match ($this) {
            self::Consent => 'Termo de consentimento',
            self::Exam => 'Exame',
            self::Prescription => 'Receita',
            self::Other => 'Outro',
        };
    }
}
