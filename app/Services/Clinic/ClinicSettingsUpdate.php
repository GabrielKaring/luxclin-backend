<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use App\Models\Clinic;

final readonly class ClinicSettingsUpdate
{
    /**
     * @param  list<array{weekday: int, count: int}>
     */
    public function __construct(
        public Clinic $clinic,
        public array $flaggedForReview,
    ) {}
}
