<?php

declare(strict_types=1);

use App\Enums\PermissionName;
use App\Enums\PlanCode;
use App\Enums\SubscriptionStatus;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Models\User;
use App\Repositories\Contracts\PermissionAuditRepositoryInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\FailingPermissionAuditRepository;

uses(RefreshDatabase::class);

const PERMISSION_MATRIX_STAFF_ROLES = ['owner', 'admin', 'professional', 'receptionist'];

function permissionMatrixMember(Clinic $clinic, string $role, array $attributes = []): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $member = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true, ...$attributes]);
    $member->assignRole($role);

    return $member->fresh();
}

function permissionMatrixGranted(Clinic $clinic, string $role): array
{
    return Role::query()->where('clinic_id', $clinic->id)->where('name', $role)->sole()
        ->permissions()->pluck('name')->sort()->values()->all();
}

function permissionMatrixSorted(array $permissions): array
{
    sort($permissions);

    return $permissions;
}

function permissionMatrixTrail(): Builder
{
    return Activity::query()->where('log_name', 'permissions');
}

function permissionMatrixCatalog(): array
{
    return permissionMatrixSorted(array_map(fn (PermissionName $permission): string => $permission->value, PermissionName::matrix()));
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();
    $this->owner = permissionMatrixMember($this->clinic, 'owner');
});

it('lê a matriz com os módulos rotulados do catálogo da equipe e os quatro papéis de equipe na ordem, o owner fixo com tudo', function (): void {
    Passport::actingAs($this->owner);

    $response = $this->getJson('/api/v1/settings/permissions')->assertOk();

    $modules = $response->json('data.modules');
    $listed = array_merge(...array_map(fn (array $module): array => array_column($module['permissions'], 'key'), $modules));
    $labels = [
        ...array_column($modules, 'label'),
        ...array_merge(...array_map(fn (array $module): array => array_column($module['permissions'], 'label'), $modules)),
    ];

    expect($modules)->toHaveCount(11)
        ->and(array_column($modules, 'key'))->each->toBeString()->not->toBeEmpty()
        ->and($labels)->each->toBeString()->not->toBeEmpty()
        ->and($listed)->toHaveCount(count(array_unique($listed)))
        ->and(permissionMatrixSorted($listed))->toBe(permissionMatrixCatalog())
        ->and($listed)->not->toContain('patients.view-own-portal');

    expect(array_column($response->json('data.roles'), 'name'))->toBe(PERMISSION_MATRIX_STAFF_ROLES)
        ->and(array_column($response->json('data.roles'), 'editable'))->toBe([false, true, true, true])
        ->and(permissionMatrixSorted($response->json('data.roles.0.permissions')))->toBe(permissionMatrixCatalog())
        ->and(permissionMatrixSorted($response->json('data.roles.3.permissions')))->toBe(permissionMatrixGranted($this->clinic, 'receptionist'));
});

it('aplica a matriz alterada já na requisição seguinte de quem tem o papel', function (string $role, Closure $change, Closure $accessAfter): void {
    $client = permissionMatrixMember($this->clinic, 'client', ['cpf' => '52998224725']);
    $member = permissionMatrixMember($this->clinic, $role);
    $permissions = permissionMatrixSorted(array_values($change(permissionMatrixGranted($this->clinic, $role))));

    Passport::actingAs($this->owner);

    $response = $this->putJson("/api/v1/settings/permissions/{$role}", ['permissions' => $permissions])
        ->assertOk()
        ->assertJsonPath('data.name', $role)
        ->assertJsonPath('data.editable', true);

    expect(permissionMatrixSorted($response->json('data.permissions')))->toBe($permissions)
        ->and(permissionMatrixGranted($this->clinic, $role))->toBe($permissions);

    Passport::actingAs(User::query()->findOrFail($member->id));

    $accessAfter($this, $client);
})->with([
    'admin perde a gestão de recursos e deixa de ver as salas' => [
        'admin',
        fn (array $granted): array => array_diff($granted, ['resources.manage']),
        fn ($test) => $test->getJson('/api/v1/rooms')->assertForbidden()->assertJsonPath('code', 'FORBIDDEN'),
    ],
    'recepção ganha a gestão de recursos e passa a ver as salas' => [
        'receptionist',
        fn (array $granted): array => [...$granted, 'resources.manage'],
        fn ($test) => $test->getJson('/api/v1/rooms')->assertOk(),
    ],
    'recepção perde a identidade completa e passa a ver o CPF mascarado' => [
        'receptionist',
        fn (array $granted): array => array_diff($granted, ['patients.view-identity']),
        fn ($test, User $client) => $test->getJson("/api/v1/clients/{$client->id}")
            ->assertOk()
            ->assertJsonPath('data.cpf', '***.982.247-**')
            ->assertJsonPath('data.birth_date', null),
    ],
]);

it('recusa editar o owner com FORBIDDEN, sem tirar dele a gestão da equipe nem gravar trilha', function (): void {
    Passport::actingAs($this->owner);

    $this->putJson('/api/v1/settings/permissions/owner', ['permissions' => []])
        ->assertForbidden()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'FORBIDDEN');

    expect(permissionMatrixGranted($this->clinic, 'owner'))->toBe(permissionMatrixSorted([...permissionMatrixCatalog(), 'billing.manage']))
        ->and(permissionMatrixTrail()->count())->toBe(0);

    $this->getJson('/api/v1/settings/permissions')->assertOk();
});

it('altera só a matriz da clínica do ator: o admin de outra clínica mantém o acesso e a própria linha', function (): void {
    $other = Clinic::factory()->create();
    $otherAdmin = permissionMatrixMember($other, 'admin');
    $otherAdminBefore = permissionMatrixGranted($other, 'admin');

    Passport::actingAs(permissionMatrixMember($this->clinic, 'admin'));

    $this->putJson('/api/v1/settings/permissions/admin', [
        'permissions' => array_values(array_diff(permissionMatrixGranted($this->clinic, 'admin'), ['resources.manage'])),
    ])->assertOk();

    Passport::actingAs(User::query()->findOrFail($otherAdmin->id));

    $this->getJson('/api/v1/rooms')->assertOk();

    expect(permissionMatrixSorted($this->getJson('/api/v1/settings/permissions')->assertOk()->json('data.roles.1.permissions')))
        ->toBe($otherAdminBefore)
        ->toContain('resources.manage');
});

it('responde ao acesso indevido à matriz com o envelope de erro certo', function (string $method, string $uri, ?string $actorRole, int $status, string $code): void {
    if ($actorRole !== null) {
        Passport::actingAs($actorRole === 'owner' ? $this->owner : permissionMatrixMember($this->clinic, $actorRole));
    }

    $this->json($method, $uri, ['permissions' => []])
        ->assertStatus($status)
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', $code);

    expect(permissionMatrixTrail()->count())->toBe(0);
})->with([
    'papel do paciente, antes da checagem de permissão' => ['PUT', '/api/v1/settings/permissions/client', 'receptionist', 404, 'NOT_FOUND'],
    'papel desconhecido, antes da autenticação' => ['PUT', '/api/v1/settings/permissions/superuser', null, 404, 'NOT_FOUND'],
]);

it('rejeita com VALIDATION_ERROR o conjunto que não é uma lista de permissões distintas da matriz', function (array $body): void {
    $before = permissionMatrixGranted($this->clinic, 'receptionist');

    Passport::actingAs($this->owner);

    $this->putJson('/api/v1/settings/permissions/receptionist', $body)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR');

    expect(permissionMatrixGranted($this->clinic, 'receptionist'))->toBe($before);
})->with([
    'permissão fora do catálogo' => [['permissions' => ['appointments.view-all', 'appointments.delete']]],
    'permissão do portal do paciente' => [['permissions' => ['patients.view-own-portal']]],
    'permissão da assinatura, que é só do owner' => [['permissions' => ['appointments.view-all', 'billing.manage']]],
    'permissão repetida' => [['permissions' => ['appointments.edit', 'appointments.edit']]],
    'campo ausente' => [[]],
    'objeto associativo em vez de lista' => [['permissions' => ['a' => 'dashboard.view']]],
]);

it('rejeita itens de tipos diferentes como fora da matriz, sem acusá-los de valor repetido', function (): void {
    Passport::actingAs($this->owner);

    $details = $this->putJson('/api/v1/settings/permissions/receptionist', ['permissions' => [5, true]])
        ->assertUnprocessable()
        ->json('details');

    $outsideMatrix = ['A permissão informada não faz parte da matriz de permissões da equipe.'];

    expect($details)->toBe(['permissions.0' => $outsideMatrix, 'permissions.1' => $outsideMatrix]);
});

it('aceita a lista vazia, revogando tudo do papel com uma entrada de trilha por permissão revogada', function (): void {
    $before = permissionMatrixGranted($this->clinic, 'professional');

    Passport::actingAs($this->owner);

    $this->putJson('/api/v1/settings/permissions/professional', ['permissions' => []])
        ->assertOk()
        ->assertJsonPath('data.permissions', []);

    $trail = permissionMatrixTrail()->get();

    expect($before)->not->toBeEmpty()
        ->and(permissionMatrixGranted($this->clinic, 'professional'))->toBe([])
        ->and($trail->pluck('description')->unique()->all())->toBe(['role.permission_revoked'])
        ->and(permissionMatrixSorted($trail->pluck('properties.permission')->all()))->toBe($before);
});

it('grava na trilha da clínica uma entrada por permissão concedida ou revogada, com ator e estado anterior e novo, e nada quando o conjunto se repete', function (): void {
    $admin = permissionMatrixMember($this->clinic, 'admin');
    $permissions = [
        ...array_diff(permissionMatrixGranted($this->clinic, 'receptionist'), ['appointments.edit']),
        'resources.manage',
    ];

    Passport::actingAs($admin);

    $this->putJson('/api/v1/settings/permissions/receptionist', ['permissions' => array_values($permissions)])->assertOk();

    $trail = permissionMatrixTrail()->orderBy('description')->get();

    expect($trail)->toHaveCount(2)
        ->and($trail->map(fn (Activity $entry): array => [
            'description' => $entry->description,
            'causer' => [$entry->causer_type, $entry->causer_id],
            'subject' => [$entry->subject_type, $entry->subject_id],
            'properties' => $entry->properties->all(),
        ])->all())->toBe([
            [
                'description' => 'role.permission_granted',
                'causer' => [User::class, $admin->id],
                'subject' => [Clinic::class, $this->clinic->id],
                'properties' => ['role' => 'receptionist', 'permission' => 'resources.manage', 'old' => false, 'new' => true],
            ],
            [
                'description' => 'role.permission_revoked',
                'causer' => [User::class, $admin->id],
                'subject' => [Clinic::class, $this->clinic->id],
                'properties' => ['role' => 'receptionist', 'permission' => 'appointments.edit', 'old' => true, 'new' => false],
            ],
        ]);

    $this->putJson('/api/v1/settings/permissions/receptionist', ['permissions' => array_values(array_reverse($permissions))])->assertOk();

    expect(permissionMatrixTrail()->count())->toBe(2);
});

it('lê a matriz carregando as permissões de todos os papéis numa única consulta', function (): void {
    app(PermissionRegistrar::class)->getPermissions();

    Passport::actingAs($this->owner);

    DB::enableQueryLog();

    $this->getJson('/api/v1/settings/permissions')->assertOk();

    $rolePermissionQueries = array_filter(
        DB::getQueryLog(),
        fn (array $query): bool => str_contains($query['query'], 'role_has_permissions'),
    );

    expect($rolePermissionQueries)->toHaveCount(1);
});

it('não deixa o cache de permissões com o conjunto anterior quando ele é repopulado antes do commit da troca', function (): void {
    $admin = permissionMatrixMember($this->clinic, 'admin');
    $registrar = app(PermissionRegistrar::class);
    $registrar->getPermissions();
    $staleCache = $registrar->getCacheRepository()->get($registrar->cacheKey);

    Activity::created(fn () => $registrar->getCacheRepository()->forever($registrar->cacheKey, $staleCache));

    Passport::actingAs($this->owner);

    $this->putJson('/api/v1/settings/permissions/admin', [
        'permissions' => array_values(array_diff(permissionMatrixGranted($this->clinic, 'admin'), ['resources.manage'])),
    ])->assertOk();

    Passport::actingAs(User::query()->findOrFail($admin->id));

    $this->getJson('/api/v1/rooms')->assertForbidden();
});

it('desfaz a troca de permissões quando a trilha não consegue ser gravada', function (): void {
    $admin = permissionMatrixMember($this->clinic, 'admin');
    $before = permissionMatrixGranted($this->clinic, 'admin');

    app()->instance(PermissionAuditRepositoryInterface::class, new FailingPermissionAuditRepository);

    Passport::actingAs($this->owner);

    $this->putJson('/api/v1/settings/permissions/admin', [
        'permissions' => array_values(array_diff($before, ['resources.manage'])),
    ])->assertServerError();

    expect(permissionMatrixGranted($this->clinic, 'admin'))->toBe($before);

    Passport::actingAs(User::query()->findOrFail($admin->id));

    $this->getJson('/api/v1/rooms')->assertOk();
});

it('aceita o papel e o corpo de exemplo que a spec publica para a troca de permissões', function (): void {
    $pathItem = Yaml::parseFile(base_path('docs/api/openapi.yaml'))['paths']['/api/v1/settings/permissions/{role}'];
    $exampleRole = array_column($pathItem['parameters'], null, 'name')['role']['example'];
    $exampleBody = ['permissions' => $pathItem['put']['requestBody']['content']['application/json']['schema']['properties']['permissions']['example']];

    Passport::actingAs($this->owner);

    $this->putJson("/api/v1/settings/permissions/{$exampleRole}", $exampleBody)
        ->assertOk()
        ->assertJsonPath('data.name', $exampleRole)
        ->assertJsonPath('data.permissions', $exampleBody['permissions']);
});

it('concede e revoga a exportação de pacientes num papel editável, com a trilha da troca', function (string $role, Closure $change, bool $granted): void {
    $permissions = array_values($change(permissionMatrixGranted($this->clinic, $role)));

    Passport::actingAs($this->owner);

    $this->putJson("/api/v1/settings/permissions/{$role}", ['permissions' => $permissions])->assertOk();

    expect(in_array('patients.export', permissionMatrixGranted($this->clinic, $role), true))->toBe($granted)
        ->and(permissionMatrixTrail()->get()->map(fn (Activity $entry): array => [
            $entry->properties['role'],
            $entry->properties['permission'],
            $entry->properties['new'],
        ])->all())->toBe([[$role, 'patients.export', $granted]]);
})->with([
    'recepção ganha' => ['receptionist', fn (array $granted): array => [...$granted, 'patients.export'], true],
    'admin perde' => ['admin', fn (array $granted): array => array_diff($granted, ['patients.export']), false],
]);

it('recusa com VALIDATION_ERROR na posição do item a concessão de permissão que quem edita não tem, sem gravar a troca inteira nem registrar trilha', function (): void {
    $before = permissionMatrixGranted($this->clinic, 'receptionist');

    Passport::actingAs(permissionMatrixMember($this->clinic, 'admin'));

    $details = $this->putJson('/api/v1/settings/permissions/receptionist', [
        'permissions' => [...$before, 'resources.manage', 'appointments.view-own'],
    ])->assertUnprocessable()->assertJsonPath('code', 'VALIDATION_ERROR')->json('details');

    expect(array_keys($details))->toBe(['permissions.'.(count($before) + 1)])
        ->and(permissionMatrixGranted($this->clinic, 'receptionist'))->toBe($before)
        ->and(permissionMatrixTrail()->count())->toBe(0);
});

it('deixa quem edita manter no papel a permissão que ele não tem, mas recusa com VALIDATION_ERROR revogá-la', function (): void {
    $before = permissionMatrixGranted($this->clinic, 'professional');

    Passport::actingAs(permissionMatrixMember($this->clinic, 'admin'));

    $kept = array_values(array_diff($before, ['financial.view-own-commissions']));

    $this->putJson('/api/v1/settings/permissions/professional', ['permissions' => $kept])->assertOk();

    $this->putJson('/api/v1/settings/permissions/professional', [
        'permissions' => array_values(array_diff($kept, ['appointments.view-own'])),
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['permissions']]);

    expect($before)->toContain('appointments.view-own')
        ->and(permissionMatrixGranted($this->clinic, 'professional'))->toBe($kept)
        ->and(permissionMatrixTrail()->get()->pluck('properties.permission')->all())->toBe(['financial.view-own-commissions']);
});

describe('com a limitação por plano ligada', function (): void {
    beforeEach(function (): void {
        config(['billing.enforce_modules' => true]);
    });

    it('mostra em cada módulo da matriz se ele faz parte do plano da clínica e, quando não faz, o menor plano que o inclui', function (): void {
        ClinicSubscription::factory()->plan(PlanCode::Profissional)->create(['clinic_id' => $this->clinic->id]);

        Passport::actingAs($this->owner);

        $availability = collect($this->getJson('/api/v1/settings/permissions')->assertOk()->json('data.modules'))
            ->mapWithKeys(fn (array $module): array => [$module['key'] => [$module['available'], $module['required_plan']]]);

        expect($availability->only(['financial', 'analytics'])->all())->toBe(['financial' => [true, null], 'analytics' => [false, 'premium']])
            ->and($availability->except(['financial', 'analytics'])->unique()->values()->all())->toBe([[true, null]]);
    });

    it('recusa com VALIDATION_ERROR na posição do item conceder permissão de módulo fora do plano, sem gravar a troca inteira nem registrar trilha', function (): void {
        $before = permissionMatrixGranted($this->clinic, 'receptionist');

        Passport::actingAs($this->owner);

        $details = $this->putJson('/api/v1/settings/permissions/receptionist', [
            'permissions' => [...$before, 'resources.manage', 'analytics.view'],
        ])->assertUnprocessable()->assertJsonPath('code', 'VALIDATION_ERROR')->json('details');

        expect(array_keys($details))->toBe(['permissions.'.(count($before) + 1)])
            ->and(permissionMatrixGranted($this->clinic, 'receptionist'))->toBe($before)
            ->and(permissionMatrixTrail()->count())->toBe(0);
    });

    it('mantém gravada no downgrade a permissão de módulo fora do plano que o papel já tinha, sem trilha de revogação, e devolve o acesso quando o plano volta', function (Closure $request): void {
        $premium = ClinicSubscription::factory()->plan(PlanCode::Premium)->create(['clinic_id' => $this->clinic->id]);
        $admin = permissionMatrixMember($this->clinic, 'admin');
        $granted = permissionMatrixGranted($this->clinic, 'admin');

        Passport::actingAs($admin);
        $this->getJson('/api/v1/financial/summary')->assertOk();

        $premium->forceFill(['status' => SubscriptionStatus::Ended, 'ended_at' => now()])->save();
        $this->getJson('/api/v1/financial/summary')->assertForbidden()->assertJsonPath('code', 'PLAN_UPGRADE_REQUIRED');

        Passport::actingAs($this->owner);
        $this->putJson('/api/v1/settings/permissions/admin', ['permissions' => $request($granted)])->assertOk();

        expect($granted)->toContain('financial.view-reports', 'financial.view-own-commissions', 'analytics.view')
            ->and(permissionMatrixGranted($this->clinic, 'admin'))->toBe(array_values(array_diff($granted, ['resources.manage'])))
            ->and(permissionMatrixTrail()->get()->pluck('properties.permission')->all())->toBe(['resources.manage']);

        ClinicSubscription::factory()->plan(PlanCode::Premium)->create(['clinic_id' => $this->clinic->id]);
        Passport::actingAs(User::query()->findOrFail($admin->id));

        $this->getJson('/api/v1/financial/summary')->assertOk();
        $this->getJson('/api/v1/analytics/age-bands')->assertOk();
    })->with([
        'pedido sem as permissões travadas' => [fn (array $granted): array => array_values(array_diff($granted, ['resources.manage', 'financial.view-reports', 'financial.view-own-commissions', 'analytics.view']))],
        'pedido reenviando as permissões travadas como a matriz as mostra' => [fn (array $granted): array => array_values(array_diff($granted, ['resources.manage']))],
    ]);

    it('lista a exportação de pacientes no módulo Pacientes, disponível e válida para o owner mesmo no plano sem módulos pagos', function (): void {
        ClinicSubscription::factory()->plan(PlanCode::Essencial)->create(['clinic_id' => $this->clinic->id]);

        Passport::actingAs($this->owner);

        $patients = collect($this->getJson('/api/v1/settings/permissions')->assertOk()->json('data.modules'))
            ->firstWhere('key', 'patients');

        expect($patients['available'])->toBeTrue()
            ->and($patients['permissions'])->toContain(['key' => 'patients.export', 'label' => 'Exportar pacientes'])
            ->and(User::query()->findOrFail($this->owner->id)->can('patients.export'))->toBeTrue();
    });
});
