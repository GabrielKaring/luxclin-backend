<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use App\Repositories\Contracts\UserRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;

class SetupTourService
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
    ) {}

    /**
     * @throws ModelNotFoundException
     */
    public function complete(User $user): CarbonInterface
    {
        return $this->users->markSetupTourCompleted($user->id, now()) ?? throw new ModelNotFoundException;
    }
}
