<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;

interface UserRepositoryInterface extends ScopedByClinic
{
    public function paginate(string $clinicId, ?string $search = null): LengthAwarePaginator;

    public function find(string $id): ?User;

    public function lockForUpdate(string $id): void;

    public function lockForNoKeyUpdate(array $ids): void;

    public function findByEmail(string $email): ?User;

    public function emailExistsIncludingTrashed(string $email, ?string $ignoreId = null): bool;

    /**
     * @param  list<string>  $emails
     * @return list<string>
     */
    public function emailsTakenIncludingTrashed(array $emails): array;

    public function findByRoleInClinic(string $clinicId, string $role): ?User;

    public function allByRoleInClinic(string $clinicId, string $role): Collection;

    public function professionalsForClinic(string $clinicId): Collection;

    public function isProfessionalInClinic(string $userId, string $clinicId): bool;

    public function loadProfessionalListing(User $professional): User;

    public function syncActiveProceduresAsProfessional(User $professional, array $procedureIds): void;

    public function create(array $data): User;

    public function update(User $user, array $data): User;

    public function delete(User $user): void;

    public function markEmailVerified(User $user): User;

    public function setLoginLock(User $user, ?CarbonInterface $lockedAt): void;

    public function markSetupTourCompleted(string $id, CarbonInterface $at): ?CarbonInterface;

    public function countActiveAdmins(string $clinicId): int;

    public function hasPortalAccountInClinic(string $clinicId): bool;

    public function hasRoleInClinic(string $userId, string $clinicId, array $roles): bool;

    public function findByCpfAndClinicForUpdate(string $cpf, string $clinicId): ?User;
}
