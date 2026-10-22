<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use Illuminate\Auth\Access\Response;

class UserPolicy
{
    public function create(User $auth, string $role): bool
    {
        if ($role === 'owner' && ! $auth->hasRole('owner')) {
            return false;
        }

        return true;
    }

    public function update(User $auth, User $target, string $newRole): Response
    {
        $denied = $this->denyUnlessManageable($auth, $target);

        if ($denied !== null) {
            return $denied;
        }

        $forbidden = $target->id === $auth->id
            || ($target->hasRole('owner') && $newRole !== 'owner')
            || ($newRole === 'owner' && ! $auth->hasRole('owner'));

        return $forbidden ? Response::deny() : Response::allow();
    }

    public function resendInvite(User $auth, User $target): Response
    {
        return $this->denyUnlessManageable($auth, $target) ?? Response::allow();
    }

    public function delete(User $auth, User $target): Response
    {
        $denied = $this->denyUnlessManageable($auth, $target);

        if ($denied !== null) {
            return $denied;
        }

        return $target->id === $auth->id || $target->hasRole('owner') ? Response::deny() : Response::allow();
    }

    private function denyUnlessManageable(User $auth, User $target): ?Response
    {
        if ($target->clinic_id !== $auth->clinic_id || $target->hasRole('client')) {
            return Response::denyAsNotFound();
        }

        if ($target->hasRole('owner') && ! $auth->hasRole('owner')) {
            return Response::deny();
        }

        return null;
    }
}
