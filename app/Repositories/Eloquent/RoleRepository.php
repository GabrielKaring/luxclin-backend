<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\ClinicRole;
use App\Enums\PermissionName;
use App\Repositories\Contracts\RoleRepositoryInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RoleRepository implements RoleRepositoryInterface
{
    protected const GUARD = 'api';

    public function __construct(
        protected readonly PermissionRegistrar $registrar,
    ) {}

    public function provisionClinicRoles(string $clinicId): void
    {
        $catalog = $this->catalog();

        foreach (ClinicRole::cases() as $clinicRole) {
            $role = Role::query()->firstOrCreate([
                $this->teamKey() => $clinicId,
                'name' => $clinicRole->value,
                'guard_name' => self::GUARD,
            ]);

            if ($role->wasRecentlyCreated || ! $clinicRole->isEditable()) {
                $role->syncPermissions($this->resolve($catalog, $clinicRole->defaultPermissions()));
            }
        }

        $this->forgetCachedPermissionsAfterCommit();
    }

    public function clinicRoles(string $clinicId): Collection
    {
        return $this->clinicRolesQuery($clinicId)
            ->whereIn('name', array_column(ClinicRole::cases(), 'value'))
            ->with('permissions')
            ->get()
            ->keyBy('name');
    }

    public function lockClinicRole(string $clinicId, ClinicRole $role): ?Role
    {
        return $this->clinicRolesQuery($clinicId)
            ->where('name', $role->value)
            ->lockForUpdate()
            ->first();
    }

    public function permissionsOf(Role $role): array
    {
        $granted = $role->permissions->pluck('name')->all();

        return array_values(array_filter(
            PermissionName::cases(),
            fn (PermissionName $permission): bool => in_array($permission->value, $granted, true),
        ));
    }

    public function syncPermissions(Role $role, array $permissions): void
    {
        $role->syncPermissions($this->resolve($this->catalog(), $permissions));

        $this->forgetCachedPermissionsAfterCommit();
    }

    protected function forgetCachedPermissionsAfterCommit(): void
    {
        DB::afterCommit(fn () => $this->registrar->forgetCachedPermissions());
    }

    /**
     * @return Builder<Role>
     */
    private function clinicRolesQuery(string $clinicId): Builder
    {
        return Role::query()
            ->where($this->teamKey(), $clinicId)
            ->where('guard_name', self::GUARD);
    }

    protected function teamKey(): string
    {
        return config('permission.column_names.team_foreign_key');
    }

    /**
     * @param  Collection<string, Permission>  $catalog
     * @param  list<PermissionName>  $permissions
     * @return list<Permission>
     */
    private function resolve(Collection $catalog, array $permissions): array
    {
        return array_map(
            fn (PermissionName $permission): Permission => $catalog->get($permission->value)
                ?? throw PermissionDoesNotExist::create($permission->value, self::GUARD),
            $permissions,
        );
    }

    /**
     * Uma consulta só para o catálogo inteiro: pelo nome, o Spatie recarregaria o cache de permissões a
     * cada sincronização.
     *
     * @return Collection<string, Permission>
     */
    protected function catalog(): Collection
    {
        return Permission::query()
            ->where('guard_name', self::GUARD)
            ->whereIn('name', array_column(PermissionName::cases(), 'value'))
            ->get()
            ->keyBy('name');
    }
}
