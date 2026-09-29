<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use App\Repositories\Contracts\UserRepositoryInterface;
use Illuminate\Auth\Access\Response;

class ProfessionalPolicy
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
    ) {}

    public function update(User $auth, User $professional): Response
    {
        return $this->users->isProfessionalInClinic($professional->id, $auth->clinic_id)
            ? Response::allow()
            : Response::denyAsNotFound();
    }
}
