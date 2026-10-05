<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\ClinicRole;
use App\Enums\PermissionName;
use App\Repositories\Contracts\RoleRepositoryInterface;
use Illuminate\Support\Collection;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class RoleRepository implements RoleRepositoryInterface
{
    private const GUARD = 'api';

    public function provisionClinicRoles(string $clinicId): void
    {
        $teamKey = config('permission.column_names.team_foreign_key');
        $catalog = $this->catalog();

        foreach (ClinicRole::cases() as $clinicRole) {
            $role = Role::query()->firstOrCreate([
                $teamKey => $clinicId,
                'name' => $clinicRole->value,
                'guard_name' => self::GUARD,
            ]);

            if ($role->wasRecentlyCreated || ! $clinicRole->isEditable()) {
                $role->syncPermissions(array_map(
                    fn (PermissionName $permission): Permission => $catalog->get($permission->value)
                        ?? throw PermissionDoesNotExist::create($permission->value, self::GUARD),
                    $clinicRole->defaultPermissions(),
                ));
            }
        }
    }

    /**
     * Uma consulta só para os quatro papéis: pelo nome, o Spatie recarregaria o cache de permissões a
     * cada sincronização.
     *
     * @return Collection<string, Permission>
     */
    private function catalog(): Collection
    {
        return Permission::query()
            ->where('guard_name', self::GUARD)
            ->whereIn('name', array_column(PermissionName::cases(), 'value'))
            ->get()
            ->keyBy('name');
    }
}
