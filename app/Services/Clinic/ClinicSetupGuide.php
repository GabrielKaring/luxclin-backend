<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use App\Enums\SetupGuideStep;
use Carbon\CarbonInterface;

final readonly class ClinicSetupGuide
{
    /**
     * @param  list<array{step: SetupGuideStep, completed: bool}>  $steps
     */
    public function __construct(
        public ?CarbonInterface $completedAt,
        public array $steps,
    ) {}
}
