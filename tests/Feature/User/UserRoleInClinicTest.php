<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use App\Repositories\Contracts\UserRepositoryInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();
    $this->otherClinic = Clinic::factory()->create();

    $this->registrar = app(PermissionRegistrar::class);
    $this->registrar->setPermissionsTeamId($this->clinic->id);

    $this->users = app(UserRepositoryInterface::class);
});

/**
 * Cria um usuário na clínica informada com o papel atribuído naquele team.
 */
function userWithRole(Clinic $clinic, string $role, array $attributes = []): User
{
    $registrar = app(PermissionRegistrar::class);
    $previous = $registrar->getPermissionsTeamId();

    $user = User::factory()->create(array_merge([
        'clinic_id' => $clinic->id,
        'is_active' => true,
    ], $attributes));

    $registrar->setPermissionsTeamId($clinic->id);
    $user->assignRole($role);
    $registrar->setPermissionsTeamId($previous);

    return $user;
}

it('hasRoleInClinic confirma o papel atribuído na própria clínica', function (): void {
    $professional = userWithRole($this->clinic, 'professional');

    expect($this->users->hasRoleInClinic($professional->id, $this->clinic->id, ['professional']))
        ->toBeTrue();
});

it('hasRoleInClinic aceita quando qualquer papel da lista bate', function (): void {
    $owner = userWithRole($this->clinic, 'owner');

    expect($this->users->hasRoleInClinic($owner->id, $this->clinic->id, ['professional', 'owner']))
        ->toBeTrue();
});

it('hasRoleInClinic recusa quando o usuário tem outro papel', function (string $role): void {
    $user = userWithRole($this->clinic, $role);

    expect($this->users->hasRoleInClinic($user->id, $this->clinic->id, ['professional', 'owner']))
        ->toBeFalse();
})->with(['client', 'receptionist', 'admin']);

it('hasRoleInClinic recusa papel atribuído no team de outra clínica', function (): void {
    // Usuário desta clínica, com o papel gravado no team da outra.
    $user = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->registrar->setPermissionsTeamId($this->otherClinic->id);
    $user->assignRole('professional');
    $this->registrar->setPermissionsTeamId($this->clinic->id);

    expect($this->users->hasRoleInClinic($user->id, $this->clinic->id, ['professional']))
        ->toBeFalse();
});

it('hasRoleInClinic recusa usuário de outra clínica', function (): void {
    $foreign = userWithRole($this->otherClinic, 'professional');

    expect($this->users->hasRoleInClinic($foreign->id, $this->clinic->id, ['professional']))
        ->toBeFalse();
});

it('hasRoleInClinic recusa usuário removido (soft-delete)', function (): void {
    $professional = userWithRole($this->clinic, 'professional');
    $professional->delete();

    expect($this->users->hasRoleInClinic($professional->id, $this->clinic->id, ['professional']))
        ->toBeFalse();
});

it('hasRoleInClinic recusa usuário sem nenhum papel', function (): void {
    $roleless = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);

    expect($this->users->hasRoleInClinic($roleless->id, $this->clinic->id, ['professional']))
        ->toBeFalse();
});

it('hasRoleInClinic recusa quando a lista de papéis está vazia', function (): void {
    $professional = userWithRole($this->clinic, 'professional');

    expect($this->users->hasRoleInClinic($professional->id, $this->clinic->id, []))
        ->toBeFalse();
});

it('hasRoleInClinic recusa papel inexistente', function (): void {
    $professional = userWithRole($this->clinic, 'professional');

    expect($this->users->hasRoleInClinic($professional->id, $this->clinic->id, ['papel-que-nao-existe']))
        ->toBeFalse();
});

it('hasRoleInClinic recusa usuário inexistente', function (): void {
    expect($this->users->hasRoleInClinic((string) Str::uuid(), $this->clinic->id, ['professional']))
        ->toBeFalse();
});

it('hasRoleInClinic independe do team ativo no registrar', function (): void {
    $professional = userWithRole($this->clinic, 'professional');

    // O team ambiente aponta para outra clínica; a resposta tem de vir do
    // parâmetro, não do estado global do registrar.
    $this->registrar->setPermissionsTeamId($this->otherClinic->id);

    expect($this->users->hasRoleInClinic($professional->id, $this->clinic->id, ['professional']))
        ->toBeTrue();
});

it('ignora vínculo da clínica apontando para papel de outra clínica', function (): void {
    $user = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    DB::table('model_has_roles')->insert([
        'role_id' => Role::query()->where('clinic_id', $this->otherClinic->id)->where('name', 'professional')->sole()->id,
        'model_type' => $user->getMorphClass(),
        'model_uuid' => $user->id,
        'clinic_id' => $this->clinic->id,
    ]);

    expect($this->users->hasRoleInClinic($user->id, $this->clinic->id, ['professional']))->toBeFalse()
        ->and($this->users->isProfessionalInClinic($user->id, $this->clinic->id))->toBeFalse()
        ->and($this->users->professionalsForClinic($this->clinic->id)->pluck('id'))->not->toContain($user->id);
});

it('hasRoleInClinic reconhece o papel global client atribuído na clínica', function (): void {
    $patient = userWithRole($this->clinic, 'client');

    expect($this->users->hasRoleInClinic($patient->id, $this->clinic->id, ['client']))->toBeTrue();
});
