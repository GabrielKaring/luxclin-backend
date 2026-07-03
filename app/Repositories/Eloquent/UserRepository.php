<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\User;
use App\Repositories\Contracts\UserRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class UserRepository implements UserRepositoryInterface
{
    public function paginate(string $clinicId, ?string $search = null): LengthAwarePaginator
    {
        return User::query()
            ->where('clinic_id', $clinicId)
            ->when($search, fn ($q) => $q->where(function ($q) use ($search): void {
                $q->where('name', 'ilike', "%{$search}%")
                    ->orWhere('email', 'ilike', "%{$search}%");
            }))
            ->with('roles')
            ->orderBy('name')
            ->paginate(15);
    }

    public function emailExistsIncludingTrashed(string $email): bool
    {
        return User::withTrashed()->where('email', $email)->exists();
    }

    public function create(array $data): User
    {
        return User::create($data);
    }

    public function update(User $user, array $data): User
    {
        $user->update($data);

        return $user->fresh(['roles']);
    }

    public function countActiveAdmins(string $clinicId): int
    {
        return User::where('clinic_id', $clinicId)
            ->where('is_active', true)
            ->whereHas('roles', fn ($q) => $q->where('name', 'admin'))
            ->count();
    }

    public function findByCpfAndClinic(string $cpf, string $clinicId): ?User
    {
        return User::where('cpf', $cpf)
            ->where('clinic_id', $clinicId)
            ->first();
    }
}
