<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface UserRepositoryInterface
{
    public function paginate(string $clinicId, ?string $search = null): LengthAwarePaginator;

    public function emailExistsIncludingTrashed(string $email): bool;

    public function create(array $data): User;

    public function update(User $user, array $data): User;

    public function countActiveAdmins(string $clinicId): int;

    public function findByCpfAndClinic(string $cpf, string $clinicId): ?User;
}
