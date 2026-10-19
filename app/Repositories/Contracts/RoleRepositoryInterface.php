<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Enums\ClinicRole;
use App\Enums\PermissionName;
use Illuminate\Support\Collection;
use Spatie\Permission\Models\Role;

interface RoleRepositoryInterface
{
    public function provisionClinicRoles(string $clinicId): void;

    /**
     * Os papéis de equipe da clínica, com as permissões carregadas, indexados pelo nome.
     *
     * @return Collection<string, Role>
     */
    public function clinicRoles(string $clinicId): Collection;

    /**
     * Trava a linha do papel até o fim da transação, para que duas alterações simultâneas não partam
     * do mesmo conjunto anterior.
     */
    public function lockClinicRole(string $clinicId, ClinicRole $role): ?Role;

    /**
     * @return list<PermissionName>
     */
    public function permissionsOf(Role $role): array;

    /**
     * @param  list<PermissionName>  $permissions
     */
    public function syncPermissions(Role $role, array $permissions): void;
}
