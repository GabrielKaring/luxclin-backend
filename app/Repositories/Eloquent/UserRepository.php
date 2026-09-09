<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\User;
use App\Repositories\Concerns\ChecksExistsInClinic;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Support\Email;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;

class UserRepository implements UserRepositoryInterface
{
    use ChecksExistsInClinic;

    public function existsInClinic(string $id, string $clinicId): bool
    {
        return $this->existsInClinicIn(User::class, $id, $clinicId);
    }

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

    public function emailExistsIncludingTrashed(string $email, ?string $ignoreId = null): bool
    {
        return User::withTrashed()
            ->where('email', Email::normalize($email))
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
            ->exists();
    }

    public function findByRoleInClinic(string $clinicId, string $role): ?User
    {
        return User::query()
            ->where('clinic_id', $clinicId)
            ->role($role)
            ->first();
    }

    public function professionalsForClinic(string $clinicId): Collection
    {
        return User::query()
            ->where('clinic_id', $clinicId)
            ->role('professional')
            ->orderBy('name')
            ->orderBy('id')
            ->get();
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

    public function find(string $id): ?User
    {
        return User::query()->find($id);
    }

    public function findByEmail(string $email): ?User
    {
        return User::query()->where('email', Email::normalize($email))->first();
    }

    public function markEmailVerified(User $user): User
    {
        $user->forceFill(['email_verified_at' => now()])->save();

        return $user->fresh(['roles']);
    }

    public function setLoginLock(User $user, ?CarbonInterface $lockedAt): void
    {
        $user->forceFill(['login_locked_at' => $lockedAt])->save();
    }

    public function countActiveAdmins(string $clinicId): int
    {
        return User::where('clinic_id', $clinicId)
            ->where('is_active', true)
            ->whereHas('roles', fn ($q) => $q->where('name', 'admin'))
            ->count();
    }

    public function hasRoleInClinic(string $userId, string $clinicId, array $roles): bool
    {
        // A relação roles() do Spatie filtra o pivô pelo team ativo no registrar
        // (estado ambiente do request). Aqui a clínica vem por parâmetro, então o
        // vínculo é consultado direto para o filtro ser sempre o $clinicId pedido.
        $pivotTable = config('permission.table_names.model_has_roles');
        $rolesTable = config('permission.table_names.roles');
        $morphKey = config('permission.column_names.model_morph_key');
        $teamKey = config('permission.column_names.team_foreign_key');
        $roleKey = config('permission.column_names.role_pivot_key') ?? 'role_id';

        return User::query()
            ->join($pivotTable, function ($join) use ($pivotTable, $morphKey): void {
                $join->on("{$pivotTable}.{$morphKey}", '=', 'users.id')
                    ->where("{$pivotTable}.model_type", '=', (new User)->getMorphClass());
            })
            ->join($rolesTable, "{$rolesTable}.id", '=', "{$pivotTable}.{$roleKey}")
            ->whereKey($userId)
            ->where('users.clinic_id', $clinicId)
            ->where("{$pivotTable}.{$teamKey}", $clinicId)
            ->where("{$rolesTable}.guard_name", 'api')
            ->whereIn("{$rolesTable}.name", $roles)
            ->exists();
    }

    public function findByCpfAndClinic(string $cpf, string $clinicId): ?User
    {
        return User::withTrashed()
            ->where('cpf', $cpf)
            ->where('clinic_id', $clinicId)
            ->first();
    }
}
