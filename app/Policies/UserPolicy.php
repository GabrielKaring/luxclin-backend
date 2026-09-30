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
        // O model User não usa HasTenantScope, então este check é o guardião
        // de isolamento entre clínicas: usuário de outra clínica "não existe".
        if ($target->clinic_id !== $auth->clinic_id) {
            return Response::denyAsNotFound();
        }

        if ($target->id === $auth->id) {
            return Response::deny();
        }

        $targetIsOwner = $target->hasRole('owner');

        if ($targetIsOwner && $newRole !== 'owner') {
            return Response::deny();
        }

        $requiresOwner = $targetIsOwner || $newRole === 'owner';

        return $requiresOwner && ! $auth->hasRole('owner')
            ? Response::deny()
            : Response::allow();
    }
}
