<?php

declare(strict_types=1);

namespace App\Services\Resource;

use App\Models\MaintenanceWindow;

final readonly class MaintenanceWindowSchedule
{
    public function __construct(
        public MaintenanceWindow $window,
        public int $flaggedForReview,
    ) {}
}
