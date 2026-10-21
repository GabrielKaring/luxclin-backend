<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\ProfessionalProfile;
use App\Models\User;
use App\Repositories\Contracts\ProfessionalProfileRepositoryInterface;

class ProfessionalProfileRepository implements ProfessionalProfileRepositoryInterface
{
    public function saveForUser(User $user, ?string $jobTitle, ?string $councilRegistration): ProfessionalProfile
    {
        return ProfessionalProfile::query()->updateOrCreate(
            ['clinic_id' => $user->clinic_id, 'user_id' => $user->id],
            ['job_title' => $jobTitle, 'council_registration' => $councilRegistration],
        );
    }

    public function existsForUser(User $user): bool
    {
        return ProfessionalProfile::query()->where('user_id', $user->id)->exists();
    }
}
