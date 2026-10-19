<?php

declare(strict_types=1);

namespace App\Enums;

enum ClinicalRecordPhotoType: string
{
    case Before = 'before';
    case After = 'after';
}
