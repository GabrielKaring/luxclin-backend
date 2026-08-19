<?php

declare(strict_types=1);

namespace App\DTOs\Clinic;

use App\Enums\OnboardingStep;

final readonly class OnboardingSession
{
    /**
     * @param  array<string, mixed>  $tokens
     */
    public function __construct(
        public array $tokens,
        public OnboardingStep $step,
    ) {}
}
