<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;

class UserPolicy
{
    public function create(User $auth, string $role): bool
    {
        if ($role === 'owner' && ! $auth->hasRole('owner')) {
            return false;
        }

        return true;
    }

    public function update(User $auth, User $target, string $newRole): bool
    {
        if ($target->clinic_id !== $auth->clinic_id) {
            abort(404);
        }

        if ($target->id === $auth->id) {
            return false;
        }

        if ($target->hasRole('owner') && ! $auth->hasRole('owner')) {
            return false;
        }

        if ($newRole === 'owner' && ! $auth->hasRole('owner')) {
            return false;
        }

        return true;
    }
}
