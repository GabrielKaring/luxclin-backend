<?php

declare(strict_types=1);

use App\Enums\OnboardingStep;
use App\Models\Clinic;
use App\Models\Room;
use App\Models\User;
use App\Services\Clinic\ClinicProvisioningService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Passport\Passport;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->useRealRoleProvisioning();
});

const CLINIC_MATRIX = [
    'analytics.view',
    'appointments.check-in',
    'appointments.create',
    'appointments.edit',
    'appointments.view-all',
    'appointments.view-own',
    'dashboard.view',
    'financial.view-own-commissions',
    'financial.view-reports',
    'medical-records.create',
    'medical-records.full-access',
    'medical-records.update',
    'medical-records.view',
    'patients.create',
    'patients.delete',
    'patients.edit',
    'patients.export',
    'patients.view',
    'patients.view-identity',
    'privacy.manage',
    'professionals.manage',
    'professionals.view',
    'resources.manage',
    'settings.manage-clinic',
    'settings.manage-services',
    'settings.manage-team',
    'settings.view-clinic',
    'users.manage',
    'users.view',
];

const CLINIC_OWNER_PERMISSIONS = [
    ...CLINIC_MATRIX,
    'billing.manage',
];

function clinicRole(string $clinicId, string $name): Role
{
    return Role::query()->where('clinic_id', $clinicId)->where('name', $name)->sole();
}

function clinicRolesSorted(array $permissions): array
{
    sort($permissions);

    return $permissions;
}

function permissionNames(Role $role): array
{
    return $role->permissions()->pluck('name')->sort()->values()->all();
}

function clinicRolesPatient(string $clinicId): User
{
    $patient = User::factory()->create(['clinic_id' => $clinicId, 'is_active' => true]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);
    $patient->assignRole('client');

    return $patient;
}

function reseedCatalog(): void
{
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    test()->seed(RolesAndPermissionsSeeder::class);
}

it('cria para toda clínica nova o papel de equipe próprio com as permissões default', function (string $role, array $expected): void {
    $clinic = Clinic::factory()->create();

    expect(permissionNames(clinicRole($clinic->id, $role)))->toBe(clinicRolesSorted($expected));
})->with([
    'owner com a matriz inteira e a gestão da assinatura' => ['owner', CLINIC_OWNER_PERMISSIONS],
    'admin com tudo menos a agenda própria' => ['admin', array_values(array_diff(CLINIC_MATRIX, ['appointments.view-own']))],
    'professional' => ['professional', [
        'appointments.check-in',
        'appointments.view-own',
        'financial.view-own-commissions',
        'medical-records.create',
        'medical-records.update',
        'medical-records.view',
        'settings.view-clinic',
    ]],
    'receptionist' => ['receptionist', [
        'appointments.check-in',
        'appointments.create',
        'appointments.edit',
        'appointments.view-all',
        'dashboard.view',
        'patients.create',
        'patients.edit',
        'patients.view',
        'patients.view-identity',
        'professionals.view',
        'settings.view-clinic',
    ]],
]);

it('isola o papel de cada clínica: revogar permissão do admin de uma não mexe no admin da outra', function (): void {
    $clinicA = Clinic::factory()->create();
    $clinicB = Clinic::factory()->create();

    $adminA = clinicRole($clinicA->id, 'admin');
    $adminB = clinicRole($clinicB->id, 'admin');
    $adminA->revokePermissionTo('resources.manage');

    expect($adminA->id)->not->toBe($adminB->id)
        ->and(permissionNames($adminA))->not->toContain('resources.manage')
        ->and(permissionNames($adminB))->toContain('resources.manage');
});

it('mantém um único papel global, o client, só com a permissão do portal, mesmo ressemeando com clínicas existentes', function (): void {
    Clinic::factory()->count(2)->create();

    reseedCatalog();

    $globalRoles = Role::query()->whereNull('clinic_id')->get();

    expect($globalRoles->pluck('name')->all())->toBe(['client'])
        ->and(permissionNames($globalRoles->sole()))->toBe(['patients.view-own-portal']);
});

it('ressemear não duplica papéis nem permissões e preserva a matriz que a clínica editou', function (): void {
    $clinic = Clinic::factory()->create();
    clinicRole($clinic->id, 'admin')->revokePermissionTo('resources.manage');
    clinicRole($clinic->id, 'professional')->givePermissionTo('patients.view');
    clinicRole($clinic->id, 'receptionist')->revokePermissionTo('dashboard.view');

    reseedCatalog();

    expect(Role::query()->where('clinic_id', $clinic->id)->count())->toBe(4)
        ->and(Permission::query()->count())->toBe(count(CLINIC_OWNER_PERMISSIONS) + 1)
        ->and(permissionNames(clinicRole($clinic->id, 'admin')))->not->toContain('resources.manage')
        ->and(permissionNames(clinicRole($clinic->id, 'professional')))->toContain('patients.view')
        ->and(permissionNames(clinicRole($clinic->id, 'receptionist')))->not->toContain('dashboard.view');
});

it('ressemear entrega ao owner de clínica existente a permissão que entrou no catálogo, sem estendê-la ao admin', function (): void {
    $clinic = Clinic::factory()->create();
    Permission::query()->where('name', 'billing.manage')->delete();

    reseedCatalog();

    expect(permissionNames(clinicRole($clinic->id, 'owner')))->toBe(clinicRolesSorted(CLINIC_OWNER_PERMISSIONS))
        ->and(permissionNames(clinicRole($clinic->id, 'admin')))->not->toContain('billing.manage');
});

it('ressemear não estende a exportação de pacientes a papel que não a tem, nem a devolve ao admin que a perdeu', function (): void {
    $clinic = Clinic::factory()->create();
    clinicRole($clinic->id, 'admin')->revokePermissionTo('patients.export');

    reseedCatalog();

    expect(permissionNames(clinicRole($clinic->id, 'owner')))->toContain('patients.export')
        ->and(permissionNames(clinicRole($clinic->id, 'admin')))->not->toContain('patients.export')
        ->and(permissionNames(clinicRole($clinic->id, 'professional')))->not->toContain('patients.export')
        ->and(permissionNames(clinicRole($clinic->id, 'receptionist')))->not->toContain('patients.export');
});

it('dá ao owner provisionado de uma segunda clínica o mesmo acesso administrativo, só aos dados dela', function (): void {
    Notification::fake();

    $clinicA = Clinic::factory()->create();
    Room::factory()->create(['clinic_id' => $clinicA->id]);
    clinicRolesPatient($clinicA->id);

    $provisioned = app(ClinicProvisioningService::class)
        ->provision('Clínica B', '11222333000181', 'Bia Dona', 'bia@clinica.com');
    Clinic::query()->whereKey($provisioned->clinic->id)->update([
        'onboarding_step' => OnboardingStep::Completed->value,
        'onboarding_completed_at' => now(),
    ]);
    $roomB = Room::factory()->create(['clinic_id' => $provisioned->clinic->id]);
    $patientB = clinicRolesPatient($provisioned->clinic->id);

    Passport::actingAs($provisioned->owner);

    $rooms = $this->getJson('/api/v1/rooms')->assertOk()->json('data');
    $clients = $this->getJson('/api/v1/clients')->assertOk()->json('data');

    expect(array_column($rooms, 'id'))->toBe([$roomB->id])
        ->and(array_column($clients, 'id'))->toBe([$patientB->id]);
});
