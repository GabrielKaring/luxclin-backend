<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\ClinicRole;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\User;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Repositories\Eloquent\UserRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const PROMOTE_ORIGINAL_NAME = 'Nome Original';

function promoteMember(Clinic $clinic, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true, 'name' => PROMOTE_ORIGINAL_NAME]);
    $user->assignRole($role);

    return $user;
}

function promoteMemberWithProfile(Clinic $clinic, ClinicRole $profileRole, string $currentRole): User
{
    $user = User::factory()->professional($clinic, $profileRole)->create(['is_active' => true, 'name' => PROMOTE_ORIGINAL_NAME]);

    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);
    $user->syncRoles([$currentRole]);

    return $user;
}

function promoteRoleOf(User $user): array
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($user->clinic_id);

    return User::query()->findOrFail($user->id)->getRoleNames()->all();
}

function promoteProfileOf(User $user): ?array
{
    $profile = DB::table('professional_profiles')->where('user_id', $user->id)->first(['job_title', 'council_registration']);

    return $profile === null ? null : (array) $profile;
}

function promoteLinksOf(User $user): array
{
    return DB::table('procedure_professional')->where('user_id', $user->id)->orderBy('procedure_id')->pluck('procedure_id')->all();
}

function promoteAssertUntouched(User $user, string $role): void
{
    $fresh = User::query()->findOrFail($user->id);

    expect($fresh->name)->toBe(PROMOTE_ORIGINAL_NAME)
        ->and($fresh->is_active)->toBeTrue()
        ->and(promoteRoleOf($user))->toBe([$role])
        ->and(promoteProfileOf($user))->toBeNull()
        ->and(promoteLinksOf($user))->toBe([]);
}

beforeEach(function (): void {
    Notification::fake();

    $this->clinic = Clinic::factory()->create();
    $this->admin = promoteMember($this->clinic, 'admin');
    $this->otherAdmin = promoteMember($this->clinic, 'admin');
    $this->owner = promoteMember($this->clinic, 'owner');
    $this->receptionist = promoteMember($this->clinic, 'receptionist');
    $this->procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->secondProcedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
});

describe('PUT /api/v1/users/{id} — quem passa a atender sem perfil', function (): void {
    it('cria perfil e vínculos de quem vira profissional com função e dois procedimentos, e a pessoa passa a aparecer em profissionais', function (): void {
        Passport::actingAs($this->admin);

        $this->putJson("/api/v1/users/{$this->receptionist->id}", [
            'name' => 'Carla Souza',
            'role' => 'professional',
            'is_active' => true,
            'job_title' => 'Biomédica esteta',
            'council_registration' => 'CRBM 54321',
            'procedure_ids' => [$this->procedure->id, $this->secondProcedure->id],
        ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Carla Souza')
            ->assertJsonPath('data.roles', ['professional'])
            ->assertJsonPath('data.is_professional', true);

        $listed = collect($this->getJson('/api/v1/professionals')->assertOk()->json('data'))->firstWhere('id', $this->receptionist->id);

        expect($listed['job_title'] ?? null)->toBe('Biomédica esteta')
            ->and($listed['council_registration'] ?? null)->toBe('CRBM 54321')
            ->and(promoteLinksOf($this->receptionist))->toEqualCanonicalizing([$this->procedure->id, $this->secondProcedure->id]);
    });

    it('cria o perfil do owner que atende, promovido por owner ou já owner', function (string $target): void {
        $member = $this->{$target};

        Passport::actingAs(promoteMember($this->clinic, 'owner'));

        $this->putJson("/api/v1/users/{$member->id}", [
            'name' => PROMOTE_ORIGINAL_NAME,
            'role' => 'owner',
            'is_active' => true,
            'is_professional' => true,
            'job_title' => 'Dermatologista',
            'procedure_ids' => [$this->procedure->id],
        ])
            ->assertOk()
            ->assertJsonPath('data.roles', ['owner'])
            ->assertJsonPath('data.is_professional', true);

        expect(promoteProfileOf($member))->toBe(['job_title' => 'Dermatologista', 'council_registration' => null])
            ->and(promoteLinksOf($member))->toBe([$this->procedure->id]);
    })->with([
        'admin promovido a owner' => ['admin'],
        'owner atual sem perfil' => ['owner'],
    ]);

    it('recusa com 422 em job_title quem passa a atender sem função, sem trocar nome, status, papel, agendamentos nem criar perfil', function (string $target, array $payload): void {
        $member = $this->{$target};
        $upcoming = Appointment::factory()->create([
            'clinic_id' => $this->clinic->id,
            'professional_id' => $member->id,
            'client_id' => User::factory()->create(['clinic_id' => $this->clinic->id])->id,
            'procedure_id' => $this->procedure->id,
            'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(2)->addHour(),
            'status' => AppointmentStatus::Confirmed,
        ]);

        Passport::actingAs(promoteMember($this->clinic, 'owner'));

        $this->putJson("/api/v1/users/{$member->id}", [
            'name' => 'Nome Trocado',
            'is_active' => false,
            'procedure_ids' => [$this->procedure->id],
            ...$payload,
        ])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonPath('details.job_title', ['A função é obrigatória.']);

        promoteAssertUntouched($member, $target);

        expect(DB::table('appointments')->where('id', $upcoming->id)->first(['status', 'review_reason']))
            ->toEqual((object) ['status' => AppointmentStatus::Confirmed->value, 'review_reason' => null]);
    })->with([
        'professional sem função' => ['receptionist', ['role' => 'professional']],
        'professional com função só de espaços' => ['receptionist', ['role' => 'professional', 'job_title' => '   ']],
        'owner que atende sem função' => ['admin', ['role' => 'owner', 'is_professional' => true]],
    ]);

    it('recusa com 422 o procedimento de outra clínica, sem trocar papel nem criar perfil', function (): void {
        $foreign = Procedure::factory()->create(['clinic_id' => Clinic::factory()->create()->id, 'is_active' => true]);

        Passport::actingAs($this->admin);

        $details = $this->putJson("/api/v1/users/{$this->receptionist->id}", [
            'name' => 'Nome Trocado',
            'role' => 'professional',
            'is_active' => true,
            'job_title' => 'Biomédica esteta',
            'procedure_ids' => [$this->procedure->id, $foreign->id],
        ])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->json('details');

        expect($details)->toBe(['procedure_ids.1' => ['Procedimento não encontrado ou inativo.']]);

        promoteAssertUntouched($this->receptionist, 'receptionist');
    });

    it('desfaz a troca de papel, o nome e o perfil quando a gravação dos vínculos falha', function (): void {
        $this->app->bind(UserRepositoryInterface::class, fn () => new class extends UserRepository
        {
            public function syncActiveProceduresAsProfessional(User $professional, array $procedureIds): void
            {
                throw new RuntimeException('falha simulada nos vínculos');
            }
        });

        $this->withoutExceptionHandling();
        Passport::actingAs($this->admin);

        expect(fn () => $this->putJson("/api/v1/users/{$this->receptionist->id}", [
            'name' => 'Nome Trocado',
            'role' => 'professional',
            'is_active' => true,
            'job_title' => 'Biomédica esteta',
            'procedure_ids' => [$this->procedure->id],
        ]))->toThrow(RuntimeException::class, 'falha simulada nos vínculos');

        promoteAssertUntouched($this->receptionist, 'receptionist');
    });
});

describe('PUT /api/v1/users/{id} — quem já tem perfil', function (): void {
    it('mantém perfil e vínculos e ignora os campos de perfil válidos enviados', function (ClinicRole $profileRole, string $currentRole, array $payload): void {
        $member = promoteMemberWithProfile($this->clinic, $profileRole, $currentRole);
        $this->procedure->professionals()->attach($member->id);
        $profileBefore = promoteProfileOf($member);

        Passport::actingAs($this->owner);

        $this->putJson("/api/v1/users/{$member->id}", [
            'name' => 'Nome Trocado',
            'is_active' => true,
            'job_title' => 'Outra função',
            'council_registration' => 'CRM 99999',
            'procedure_ids' => [$this->secondProcedure->id],
            ...$payload,
        ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Nome Trocado')
            ->assertJsonPath('data.roles', [$payload['role']])
            ->assertJsonPath('data.is_professional', true);

        expect(promoteProfileOf($member))->toBe($profileBefore)
            ->and(promoteLinksOf($member))->toBe([$this->procedure->id]);
    })->with([
        'profissional continua profissional' => [ClinicRole::Professional, 'professional', ['role' => 'professional']],
        'recepção rebaixada volta a profissional' => [ClinicRole::Professional, 'receptionist', ['role' => 'professional']],
        'owner com perfil e is_professional' => [ClinicRole::Owner, 'owner', ['role' => 'owner', 'is_professional' => true]],
    ]);
});

describe('PUT /api/v1/users/{id} — papéis que não atendem', function (): void {
    it('salva sem criar perfil e ignora os campos de perfil', function (string $target, string $role, Closure $profileFields): void {
        $member = $this->{$target};

        Passport::actingAs(promoteMember($this->clinic, 'owner'));

        $this->putJson("/api/v1/users/{$member->id}", [
            'name' => PROMOTE_ORIGINAL_NAME,
            'role' => $role,
            'is_active' => true,
            ...$profileFields->call($this),
        ])
            ->assertOk()
            ->assertJsonPath('data.roles', [$role])
            ->assertJsonPath('data.is_professional', false);

        expect(promoteProfileOf($member))->toBeNull()
            ->and(promoteLinksOf($member))->toBe([]);
    })->with([
        'recepção vira admin com campos válidos e is_professional' => ['receptionist', 'admin', fn () => ['job_title' => 'Biomédica esteta', 'procedure_ids' => [$this->procedure->id], 'is_professional' => true]],
        'admin vira recepção com campos inválidos' => ['admin', 'receptionist', fn () => ['job_title' => str_repeat('a', 81), 'council_registration' => ['x'], 'procedure_ids' => ['nao-uuid'], 'is_professional' => 'talvez']],
        'admin promovido a owner sem is_professional' => ['admin', 'owner', fn () => ['job_title' => 'Biomédica esteta', 'procedure_ids' => [$this->procedure->id]]],
        'owner atual com is_professional falso' => ['owner', 'owner', fn () => ['job_title' => 'Biomédica esteta', 'procedure_ids' => [$this->procedure->id], 'is_professional' => false]],
    ]);
});

describe('PUT /api/v1/users/{id} — acesso', function (): void {
    it('recusa sem criar perfil nem trocar papel', function (string $actor, string $target, array $payload, int $status): void {
        $member = $target === 'foreign' ? promoteMember(Clinic::factory()->create(), 'receptionist') : $this->{$target};
        $roleBefore = promoteRoleOf($member)[0];
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

        Passport::actingAs($this->{$actor});

        $this->putJson("/api/v1/users/{$member->id}", [
            'name' => 'Nome Trocado',
            'is_active' => true,
            'job_title' => 'Biomédica esteta',
            'procedure_ids' => [$this->procedure->id],
            ...$payload,
        ])->assertStatus($status);

        promoteAssertUntouched($member, $roleBefore);
    })->with([
        'editar a si mesmo' => ['admin', 'admin', ['role' => 'professional'], 403],
        'admin promovendo a owner que atende' => ['admin', 'receptionist', ['role' => 'owner', 'is_professional' => true], 403],
        'alvo de outra clínica' => ['admin', 'foreign', ['role' => 'professional'], 404],
    ]);
});
