<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use App\Repositories\Contracts\PermissionAuditRepositoryInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\FailingPermissionAuditRepository;

uses(RefreshDatabase::class);

function userRoleTrailMember(Clinic $clinic, string $role, array $attributes = []): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $member = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true, ...$attributes]);
    $member->assignRole($role);

    return $member->fresh();
}

function userRoleTrail(): Builder
{
    return Activity::query()->where('log_name', 'permissions');
}

function userRoleTrailEntries(): array
{
    return userRoleTrail()->get()->map(fn (Activity $entry): array => [
        'description' => $entry->description,
        'causer' => [$entry->causer_type, $entry->causer_id],
        'subject' => [$entry->subject_type, $entry->subject_id],
        'properties' => $entry->properties->all(),
    ])->all();
}

function userRoleTrailRolesInClinic(string $userId, string $clinicId): array
{
    return DB::table('model_has_roles')
        ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
        ->where('model_has_roles.model_uuid', $userId)
        ->where('model_has_roles.clinic_id', $clinicId)
        ->pluck('roles.name')
        ->all();
}

beforeEach(function (): void {
    Notification::fake();

    $this->clinic = Clinic::factory()->create();
    $this->admin = userRoleTrailMember($this->clinic, 'admin');
});

it('registra na trilha de permissões a atribuição do papel a quem é cadastrado, com o ator e sem papel anterior', function (string $uri, array $payload, string $role): void {
    Passport::actingAs($this->admin);

    $created = $this->postJson($uri, $payload)->assertCreated()->json('data.id');

    expect(userRoleTrailEntries())->toBe([[
        'description' => 'user.role_assigned',
        'causer' => [User::class, $this->admin->id],
        'subject' => [User::class, $created],
        'properties' => ['old' => null, 'new' => $role],
    ]]);
})->with([
    'colaborador pela gestão de usuários' => [
        '/api/v1/users',
        ['name' => 'Novo Colaborador', 'email' => 'novo@luxclin.app.br', 'role' => 'receptionist'],
        'receptionist',
    ],
    'profissional pelo cadastro de profissionais' => [
        '/api/v1/professionals',
        ['name' => 'Ana Lima', 'email' => 'ana@luxclin.app.br', 'job_title' => 'Biomédica esteta', 'council_registration' => 'CRBM 12345', 'procedure_ids' => []],
        'professional',
    ],
]);

it('registra a troca de papel do usuário com o papel anterior e o novo', function (): void {
    $member = userRoleTrailMember($this->clinic, 'professional');

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/users/{$member->id}", ['name' => $member->name, 'role' => 'receptionist', 'is_active' => true])
        ->assertOk();

    expect(userRoleTrailEntries())->toBe([[
        'description' => 'user.role_changed',
        'causer' => [User::class, $this->admin->id],
        'subject' => [User::class, $member->id],
        'properties' => ['old' => 'professional', 'new' => 'receptionist'],
    ]]);
});

it('não registra nada quando a edição mantém o papel do usuário', function (array $changes): void {
    $member = userRoleTrailMember($this->clinic, 'professional');

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/users/{$member->id}", ['name' => $member->name, 'role' => 'professional', 'is_active' => true, ...$changes])
        ->assertOk();

    expect(userRoleTrail()->count())->toBe(0);
})->with([
    'só o nome' => [['name' => 'Nome Corrigido']],
    'só a desativação' => [['is_active' => false]],
]);

it('não deixa usuário nem convite quando a trilha da atribuição não consegue ser gravada', function (): void {
    app()->instance(PermissionAuditRepositoryInterface::class, new FailingPermissionAuditRepository);

    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/users', ['name' => 'Novo Colaborador', 'email' => 'novo@luxclin.app.br', 'role' => 'receptionist'])
        ->assertServerError();

    expect(User::withTrashed()->where('email', 'novo@luxclin.app.br')->exists())->toBeFalse();

    Notification::assertNothingSent();
});

it('não muda nome, status nem papel quando a trilha da troca de papel não consegue ser gravada', function (): void {
    $member = userRoleTrailMember($this->clinic, 'professional', ['name' => 'Nome Original']);

    app()->instance(PermissionAuditRepositoryInterface::class, new FailingPermissionAuditRepository);

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/users/{$member->id}", ['name' => 'Nome Novo', 'role' => 'receptionist', 'is_active' => false])
        ->assertServerError();

    $after = User::query()->findOrFail($member->id);

    expect($after->name)->toBe('Nome Original')
        ->and($after->is_active)->toBeTrue()
        ->and(userRoleTrailRolesInClinic($member->id, $this->clinic->id))->toBe(['professional']);
});
