<?php

declare(strict_types=1);

namespace App\DTOs\Clinic;

use App\Enums\TrialRoutineOutcome;

readonly class TrialRoutineEntry
{
    public function __construct(
        public string $clinicId,
        public TrialRoutineOutcome $outcome,
    ) {}
}
