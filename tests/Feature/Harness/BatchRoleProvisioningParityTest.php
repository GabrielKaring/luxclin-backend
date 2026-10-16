<?php

declare(strict_types=1);

use App\Enums\ClinicRole;
use App\Enums\PermissionName;
use App\Models\Clinic;
use App\Models\User;
use App\Repositories\Contracts\RoleRepositoryInterface;
use App\Repositories\Eloquent\RoleRepository;
use App\Services\Clinic\ClinicProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\BatchRoleRepository;
use Tests\Support\TestShortcuts;

uses(RefreshDatabase::class);

function clinicWithoutRoles(): Clinic
{
    return Clinic::query()->forceCreate(Clinic::factory()->raw());
}

function clinicRolesSnapshot(Clinic $clinic): array
{
    return Role::query()
        ->where('clinic_id', $clinic->id)
        ->with('permissions')
        ->orderBy('name')
        ->get()
        ->map(fn (Role $role): array => [
            $role->name,
            $role->guard_name,
            $role->clinic_id === $clinic->id,
            $role->permissions->pluck('name')->sort()->values()->all(),
        ])
        ->all();
}

function clinicRoleIds(Clinic $clinic): array
{
    return Role::query()->where('clinic_id', $clinic->id)->pluck('id')->all();
}

function clinicPivotRoleIds(Clinic $clinic): array
{
    return DB::table('role_has_permissions')->whereIn('role_id', clinicRoleIds($clinic))->pluck('role_id')->all();
}

it('dá a cada clínica pelo lote os mesmos papéis e permissões do caminho real, só nela e sem tocar o histórico', function (): void {
    [$real, $batchB, $batchC] = [clinicWithoutRoles(), clinicWithoutRoles(), clinicWithoutRoles()];
    $realActivities = Activity::query()->count();
    app(RoleRepository::class)->provisionClinicRoles($real->id);
    $realActivities = Activity::query()->count() - $realActivities;

    app(BatchRoleRepository::class)->provisionClinicRoles($batchB->id);

    $pivotsBeforeC = DB::table('role_has_permissions')->count();
    $batchActivities = Activity::query()->count();
    app(BatchRoleRepository::class)->provisionClinicRoles($batchC->id);
    $batchActivities = Activity::query()->count() - $batchActivities;
    $pivotsInsertedForC = DB::table('role_has_permissions')->count() - $pivotsBeforeC;

    $expected = clinicRolesSnapshot($real);

    expect($expected)->toHaveCount(count(ClinicRole::cases()))
        ->and(clinicRolesSnapshot($batchB))->toBe($expected)
        ->and(clinicRolesSnapshot($batchC))->toBe($expected)
        ->and(clinicPivotRoleIds($batchB))->toHaveCount(count(clinicPivotRoleIds($real)))
        ->and(clinicPivotRoleIds($batchC))->toHaveCount($pivotsInsertedForC)
        ->and(array_intersect(clinicRoleIds($batchB), clinicRoleIds($batchC)))->toBe([])
        ->and($realActivities)->toBe(0)
        ->and($batchActivities)->toBe(0);
});

it('cai no caminho real sem duplicar nada quando a clínica já tem papéis', function (): void {
    $clinic = clinicWithoutRoles();
    app(BatchRoleRepository::class)->provisionClinicRoles($clinic->id);
    $snapshot = clinicRolesSnapshot($clinic);
    $pivots = count(clinicPivotRoleIds($clinic));

    app(BatchRoleRepository::class)->provisionClinicRoles($clinic->id);

    expect(clinicRolesSnapshot($clinic))->toBe($snapshot)
        ->and(clinicPivotRoleIds($clinic))->toHaveCount($pivots);
});

it('falha como o caminho real e grava o mesmo que ele quando o catálogo não cobre os defaults', function (): void {
    [$real, $batch] = [clinicWithoutRoles(), clinicWithoutRoles()];
    Permission::query()->where('name', PermissionName::SettingsManageTeam->value)->delete();
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    expect(fn () => app(RoleRepository::class)->provisionClinicRoles($real->id))->toThrow(PermissionDoesNotExist::class)
        ->and(fn () => app(BatchRoleRepository::class)->provisionClinicRoles($batch->id))->toThrow(PermissionDoesNotExist::class)
        ->and(clinicRolesSnapshot($batch))->toBe(clinicRolesSnapshot($real));
});

it('deixa a permissão do papel novo visível na mesma transação, mesmo com o cache de permissões já aquecido', function (): void {
    app(PermissionRegistrar::class)->getPermissions();
    $clinic = clinicWithoutRoles();

    $granted = DB::transaction(function () use ($clinic): bool {
        app(BatchRoleRepository::class)->provisionClinicRoles($clinic->id);

        app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);
        $owner = User::factory()->create(['clinic_id' => $clinic->id]);
        $owner->assignRole(ClinicRole::Owner->value);

        return $owner->hasPermissionTo(PermissionName::SettingsManageTeam->value);
    });

    expect($granted)->toBeTrue();
});

it('liga o lote à clínica da factory só quando o atalho de papéis está ativo', function (): void {
    $expected = TestShortcuts::enabled('roles') ? BatchRoleRepository::class : RoleRepository::class;

    expect(app(RoleRepositoryInterface::class)::class)->toBe($expected);
});

it('mantém o provisionamento de clínica no caminho real com o lote ligado', function (): void {
    $this->useBatchRoleProvisioning();

    $roles = (new ReflectionProperty(ClinicProvisioningService::class, 'roles'))
        ->getValue(app(ClinicProvisioningService::class));

    expect(app(RoleRepositoryInterface::class))->toBeInstanceOf(BatchRoleRepository::class)
        ->and($roles)->toBeInstanceOf(RoleRepository::class)
        ->and($roles)->not->toBeInstanceOf(BatchRoleRepository::class);
});
