<?php

declare(strict_types=1);

namespace App\Enums;

use App\Models\ClinicalRecordPhoto;

enum ClinicalPhotoVariant: string
{
    case Full = 'full';

    case Thumb = 'thumb';

    public function pathOf(ClinicalRecordPhoto $photo): string
    {
        return match ($this) {
            self::Full => $photo->path,
            self::Thumb => $photo->thumbnail_path ?? $photo->path,
        };
    }
}
