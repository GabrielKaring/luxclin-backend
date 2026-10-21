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
        // de isolamento entre clínicas: usuário de outra clínica, ou cliente do portal, "não existe" aqui.
        if ($target->clinic_id !== $auth->clinic_id || $target->hasRole('client')) {
            return Response::denyAsNotFound();
        }

        $targetIsOwner = $target->hasRole('owner');
        $requiresOwner = $targetIsOwner || $newRole === 'owner';

        $denied = $target->id === $auth->id
            || ($targetIsOwner && $newRole !== 'owner')
            || ($requiresOwner && ! $auth->hasRole('owner'));

        return $denied ? Response::deny() : Response::allow();
    }
}
