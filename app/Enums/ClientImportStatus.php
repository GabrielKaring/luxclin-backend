<?php

declare(strict_types=1);

namespace App\Enums;

enum ClientImportStatus: string
{
    case Analyzing = 'analyzing';
    case Analyzed = 'analyzed';
    case AnalysisFailed = 'analysis_failed';
    case Importing = 'importing';
    case Completed = 'completed';
    case ImportFailed = 'import_failed';
    case Expired = 'expired';

    public function isActive(): bool
    {
        return match ($this) {
            self::Analyzing, self::Importing => true,
            self::Analyzed, self::AnalysisFailed, self::Completed, self::ImportFailed, self::Expired => false,
        };
    }

    public function canReanalyze(): bool
    {
        return match ($this) {
            self::Analyzed, self::AnalysisFailed => true,
            self::Analyzing, self::Importing, self::Completed, self::ImportFailed, self::Expired => false,
        };
    }

    public function canImport(): bool
    {
        return match ($this) {
            self::Analyzed, self::ImportFailed => true,
            self::Analyzing, self::AnalysisFailed, self::Importing, self::Completed, self::Expired => false,
        };
    }

    public function isPartialImport(): bool
    {
        return match ($this) {
            self::Importing, self::ImportFailed => true,
            self::Analyzing, self::Analyzed, self::AnalysisFailed, self::Completed, self::Expired => false,
        };
    }

    /**
     * @return list<self>
     */
    public static function active(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $status): bool => $status->isActive()));
    }
}
