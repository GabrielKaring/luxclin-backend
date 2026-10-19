<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\PermissionName;
use App\Models\Clinic;
use App\Repositories\Contracts\RoleRepositoryInterface;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Semeia o catálogo de permissões, o papel global `client` e os papéis da equipe de cada clínica que
 * já existe. Os papéis de clínica nova nascem no provisionamento dela.
 */
class RolesAndPermissionsSeeder extends Seeder
{
    private const GUARD = 'api';

    private const CLIENT_ROLE = 'client';

    public function run(RoleRepositoryInterface $roles): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (PermissionName::cases() as $permission) {
            Permission::query()->firstOrCreate(['name' => $permission->value, 'guard_name' => self::GUARD]);
        }

        Role::query()
            ->firstOrCreate([
                config('permission.column_names.team_foreign_key') => null,
                'name' => self::CLIENT_ROLE,
                'guard_name' => self::GUARD,
            ])
            ->syncPermissions([PermissionName::PatientsViewOwnPortal]);

        Clinic::query()->pluck('id')->each(fn (string $clinicId) => $roles->provisionClinicRoles($clinicId));
    }
}
