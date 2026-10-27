<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->useRealRoleProvisioning();
});

function grantPatientsExportMigration(): Migration
{
    return require database_path('migrations/2026_10_23_000002_grant_patients_export_permission.php');
}

function exportGrantRole(?string $clinicId, string $name): Role
{
    return Role::query()->where('clinic_id', $clinicId)->where('name', $name)->sole();
}

function exportGrantPermissions(?string $clinicId, string $name): array
{
    return exportGrantRole($clinicId, $name)->permissions()->pluck('name')->sort()->values()->all();
}

function clinicsBeforeExportPermission(int $count): array
{
    $clinics = Clinic::factory()->count($count)->create()->all();
    Permission::query()->where('name', 'patients.export')->delete();
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    return $clinics;
}

function exportGrantMember(Clinic $clinic, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);
    $member = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $member->assignRole($role);

    return $member;
}

it('concede a exportação de pacientes ao owner e ao admin de todas as clínicas existentes, sem tocar os outros papéis nem a matriz editada', function (): void {
    [$clinicA, $clinicB] = clinicsBeforeExportPermission(2);
    exportGrantRole($clinicA->id, 'professional')->givePermissionTo('patients.view');
    exportGrantRole($clinicB->id, 'receptionist')->revokePermissionTo('dashboard.view');
    $untouched = [
        'professional A' => exportGrantPermissions($clinicA->id, 'professional'),
        'receptionist A' => exportGrantPermissions($clinicA->id, 'receptionist'),
        'professional B' => exportGrantPermissions($clinicB->id, 'professional'),
        'receptionist B' => exportGrantPermissions($clinicB->id, 'receptionist'),
        'client' => exportGrantPermissions(null, 'client'),
    ];

    grantPatientsExportMigration()->up();

    expect(Permission::query()->where('name', 'patients.export')->sole()->guard_name)->toBe('api');

    foreach ([$clinicA, $clinicB] as $clinic) {
        expect(exportGrantPermissions($clinic->id, 'owner'))->toContain('patients.export')
            ->and(exportGrantPermissions($clinic->id, 'admin'))->toContain('patients.export');
    }

    expect([
        'professional A' => exportGrantPermissions($clinicA->id, 'professional'),
        'receptionist A' => exportGrantPermissions($clinicA->id, 'receptionist'),
        'professional B' => exportGrantPermissions($clinicB->id, 'professional'),
        'receptionist B' => exportGrantPermissions($clinicB->id, 'receptionist'),
        'client' => exportGrantPermissions(null, 'client'),
    ])->toBe($untouched)
        ->and($untouched['professional A'])->toContain('patients.view')
        ->and($untouched['receptionist B'])->not->toContain('dashboard.view');
});

it('libera a exportação ao admin já na checagem seguinte, sem esperar o cache de permissões expirar', function (): void {
    [$clinic] = clinicsBeforeExportPermission(1);
    $admin = exportGrantMember($clinic, 'admin');

    expect(User::query()->findOrFail($admin->id)->can('patients.export'))->toBeFalse();

    grantPatientsExportMigration()->up();

    expect(User::query()->findOrFail($admin->id)->can('patients.export'))->toBeTrue();
});

it('remove a permissão de exportação e as concessões dela ao desfazer a migração', function (): void {
    [$clinic] = clinicsBeforeExportPermission(1);
    $migration = grantPatientsExportMigration();
    $migration->up();

    $migration->down();

    expect(Permission::query()->where('name', 'patients.export')->exists())->toBeFalse()
        ->and(exportGrantPermissions($clinic->id, 'owner'))->not->toContain('patients.export')
        ->and(exportGrantPermissions($clinic->id, 'admin'))->not->toContain('patients.export');
});
