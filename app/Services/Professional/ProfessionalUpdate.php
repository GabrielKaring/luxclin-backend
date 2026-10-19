<?php

declare(strict_types=1);

namespace App\Services\Professional;

use App\Models\User;

final readonly class ProfessionalUpdate
{
    /**
     * @param  int|null  $flaggedForReview  null quando a edição não desativou
     */
    public function __construct(
        public User $professional,
        public ?int $flaggedForReview,
    ) {}
}
