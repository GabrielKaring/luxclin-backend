<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\ProfessionalProfile;
use App\Models\User;

interface ProfessionalProfileRepositoryInterface
{
    public function saveForUser(User $user, ?string $jobTitle, ?string $councilRegistration): ProfessionalProfile;

    public function existsForUser(User $user): bool;
}
