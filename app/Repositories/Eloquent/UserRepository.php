<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\AppointmentStatus;
use App\Enums\ClinicRole;
use App\Models\User;
use App\Repositories\Concerns\ChecksExistsInClinic;
use App\Repositories\Concerns\QueriesProfessionalsInClinic;
use App\Repositories\Concerns\QueriesUsersByRoleInClinic;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Support\Email;
use App\Support\LikePattern;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;

class UserRepository implements UserRepositoryInterface
{
    use ChecksExistsInClinic, QueriesProfessionalsInClinic, QueriesUsersByRoleInClinic;

    private const CLIENT_ROLE = 'client';

    private const ACTIVE_ADMINS_LOCK_NAMESPACE = 'active_admins';

    public function existsInClinic(string $id, string $clinicId): bool
    {
        return $this->existsInClinicIn(User::class, $id, $clinicId);
    }

    public function paginate(string $clinicId, ?string $search = null): LengthAwarePaginator
    {
        return $this->withRoleInClinic($clinicId, array_column(ClinicRole::cases(), 'value'))
            ->when($search, fn ($q) => $q->where(function ($q) use ($search): void {
                $q->where('name', 'ilike', LikePattern::contains($search))
                    ->orWhere('email', 'ilike', LikePattern::contains($search));
            }))
            ->with(['roles', 'professionalProfile'])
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

    public function allByRoleInClinic(string $clinicId, string $role): Collection
    {
        return $this->withRoleInClinic($clinicId, [$role])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }

    public function professionalsForClinic(string $clinicId): Collection
    {
        return $this->withProfessionalProfileInClinic($clinicId)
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

    public function delete(User $user): void
    {
        $user->delete();
    }

    public function find(string $id): ?User
    {
        return User::query()->find($id);
    }

    public function findForClinic(string $clinicId, string $id): ?User
    {
        return User::query()->where('clinic_id', $clinicId)->find($id);
    }

    public function lockForUpdate(string $id): void
    {
        User::query()->whereKey($id)->lockForUpdate()->first(['id']);
    }

    public function lockForNoKeyUpdate(array $ids): void
    {
        User::query()->whereKey($ids)->orderBy('id')->lock('for no key update')->get(['id']);
    }

    public function lockInClinicAndRefresh(string $clinicId, User $user): void
    {
        User::query()->where('clinic_id', $clinicId)->whereKey($user->id)->orderBy('id')->lock('for no key update')->get(['id']);

        $user->refresh();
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

    public function markSetupTourCompleted(string $id, CarbonInterface $at): ?CarbonInterface
    {
        User::query()
            ->whereKey($id)
            ->whereNull('setup_tour_completed_at')
            ->update(['setup_tour_completed_at' => $at]);

        return User::query()->find($id, ['id', 'setup_tour_completed_at'])?->setup_tour_completed_at;
    }

    public function lockActiveAdminsForTransaction(string $clinicId): void
    {
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [self::ACTIVE_ADMINS_LOCK_NAMESPACE.':'.$clinicId]);
    }

    public function countActiveAdmins(string $clinicId): int
    {
        return User::where('clinic_id', $clinicId)
            ->where('is_active', true)
            ->whereHas('roles', fn ($q) => $q->where('name', 'admin'))
            ->count();
    }

    public function hasPortalAccountInClinic(string $clinicId): bool
    {
        return $this->withRoleInClinic($clinicId, [self::CLIENT_ROLE])
            ->whereNotNull('users.password')
            ->exists();
    }

    public function isProfessionalInClinic(string $userId, string $clinicId): bool
    {
        return $this->withProfessionalProfileInClinic($clinicId)->whereKey($userId)->exists();
    }

    public function hasRoleInClinic(string $userId, string $clinicId, array $roles): bool
    {
        return $this->withRoleInClinic($clinicId, $roles)->whereKey($userId)->exists();
    }

    public function findByCpfAndClinicForUpdate(string $cpf, string $clinicId): ?User
    {
        return User::withTrashed()
            ->where('cpf', $cpf)
            ->where('clinic_id', $clinicId)
            ->orderByRaw('deleted_at IS NOT NULL')
            ->lockForUpdate()
            ->first();
    }

    public function findInClinicWithTrashedForUpdate(string $clinicId, string $id): ?User
    {
        return User::withTrashed()
            ->where('clinic_id', $clinicId)
            ->whereKey($id)
            ->lockForUpdate()
            ->first();
    }
}
