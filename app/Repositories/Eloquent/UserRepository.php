<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\AppointmentStatus;
use App\Models\User;
use App\Repositories\Concerns\ChecksExistsInClinic;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Support\Email;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Query\Builder as QueryBuilder;

class UserRepository implements UserRepositoryInterface
{
    use ChecksExistsInClinic;

    private const PROFESSIONAL_ROLES = ['professional', 'owner'];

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
        return $this->withRoleInClinic($clinicId, self::PROFESSIONAL_ROLES)
            ->with($this->professionalListingRelations())
            ->withCount($this->professionalListingCounts())
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    public function loadProfessionalListing(User $professional): User
    {
        return $professional
            ->load($this->professionalListingRelations())
            ->loadCount($this->professionalListingCounts());
    }

    public function syncActiveProceduresAsProfessional(User $professional, array $procedureIds): void
    {
        $linkedActive = $professional->proceduresAsProfessional()
            ->where('procedures.is_active', true)
            ->pluck('procedures.id')
            ->all();

        $professional->proceduresAsProfessional()->detach(array_values(array_diff($linkedActive, $procedureIds)));
        $professional->proceduresAsProfessional()->syncWithoutDetaching($procedureIds);
    }

    /**
     * @return array<int|string, mixed>
     */
    private function professionalListingRelations(): array
    {
        return [
            'roles',
            'professionalProfile',
            'currentAbsence',
            'nextAbsence',
            'proceduresAsProfessional' => fn (BelongsToMany $procedures) => $procedures
                ->select('procedures.id', 'procedures.category')
                ->where('procedures.is_active', true)
                ->orderBy('procedures.name'),
        ];
    }

    /**
     * @return array<string, Closure>
     */
    private function professionalListingCounts(): array
    {
        return [
            'appointmentsAsProfessional as upcoming_appointments_count' => fn (Builder $appointments) => $appointments
                ->whereIn('status', AppointmentStatus::valuesStillOpen())
                ->where('starts_at', '>', now()),
        ];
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

    public function lockForUpdate(string $id): void
    {
        User::query()->whereKey($id)->lockForUpdate()->first(['id']);
    }

    public function lockForNoKeyUpdate(array $ids): void
    {
        User::query()->whereKey($ids)->orderBy('id')->lock('for no key update')->get(['id']);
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

    public function isProfessionalInClinic(string $userId, string $clinicId): bool
    {
        return $this->hasRoleInClinic($userId, $clinicId, self::PROFESSIONAL_ROLES);
    }

    public function hasRoleInClinic(string $userId, string $clinicId, array $roles): bool
    {
        return $this->withRoleInClinic($clinicId, $roles)->whereKey($userId)->exists();
    }

    /**
     * Consulta o pivô direto: a relação roles() do Spatie filtraria pelo team ambiente, não pelo $clinicId.
     *
     * @param  list<string>  $roles
     * @return Builder<User>
     */
    private function withRoleInClinic(string $clinicId, array $roles): Builder
    {
        $pivotTable = config('permission.table_names.model_has_roles');
        $rolesTable = config('permission.table_names.roles');
        $morphKey = config('permission.column_names.model_morph_key');
        $teamKey = config('permission.column_names.team_foreign_key');
        $roleKey = config('permission.column_names.role_pivot_key') ?? 'role_id';

        return User::query()
            ->where('users.clinic_id', $clinicId)
            ->whereExists(fn (QueryBuilder $query) => $query
                ->from($pivotTable)
                ->join($rolesTable, "{$rolesTable}.id", '=', "{$pivotTable}.{$roleKey}")
                ->whereColumn("{$pivotTable}.{$morphKey}", 'users.id')
                ->where("{$pivotTable}.model_type", (new User)->getMorphClass())
                ->where("{$pivotTable}.{$teamKey}", $clinicId)
                ->where(fn (QueryBuilder $scope) => $scope
                    ->whereNull("{$rolesTable}.{$teamKey}")
                    ->orWhere("{$rolesTable}.{$teamKey}", $clinicId))
                ->where("{$rolesTable}.guard_name", 'api')
                ->whereIn("{$rolesTable}.name", $roles));
    }

    public function findByCpfAndClinic(string $cpf, string $clinicId): ?User
    {
        return User::withTrashed()
            ->where('cpf', $cpf)
            ->where('clinic_id', $clinicId)
            ->first();
    }
}
