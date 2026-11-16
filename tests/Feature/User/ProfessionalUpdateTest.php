<?php

declare(strict_types=1);

use App\Enums\ClinicRole;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\ProfessionalProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

function updateMember(Clinic $clinic, string $role, array $attributes = []): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create([...$attributes, 'clinic_id' => $clinic->id, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

function updateProcedure(Clinic $clinic, bool $active = true): Procedure
{
    return Procedure::factory()->create(['clinic_id' => $clinic->id, 'is_active' => $active]);
}

function linkedProcedureIds(User $user): array
{
    return DB::table('procedure_professional')->where('user_id', $user->id)->orderBy('procedure_id')->pluck('procedure_id')->all();
}

function sortedIds(string ...$ids): array
{
    sort($ids);

    return $ids;
}

function updatePayload(array $overrides = []): array
{
    return [
        'name' => 'Ana Souza',
        'job_title' => 'Dermatologista',
        'council_registration' => 'CRM 999',
        'procedure_ids' => [],
        ...$overrides,
    ];
}

beforeEach(function (): void {
    Notification::fake();

    $this->clinic = Clinic::factory()->create();
    $this->admin = updateMember($this->clinic, 'admin');
    $this->professional = updateMember($this->clinic, 'professional', ['name' => 'Ana Lima', 'email' => 'ana@luxclin.app.br']);
    ProfessionalProfile::factory()->create([
        'user_id' => $this->professional->id,
        'clinic_id' => $this->clinic->id,
        'job_title' => 'Esteticista',
        'council_registration' => 'CRBM 1',
    ]);
});

describe('PUT /api/v1/professionals/{id} — edição', function (): void {
    it('atualiza nome, função e registro, ignora o e-mail enviado e mantém o status quando is_active é omitido', function (): void {
        Passport::actingAs($this->admin);

        $this->putJson("/api/v1/professionals/{$this->professional->id}", updatePayload([
            'email' => 'outro@luxclin.app.br',
        ]))
            ->assertOk()
            ->assertJsonMissingPath('data.flagged_for_review')
            ->assertJsonPath('data.id', $this->professional->id)
            ->assertJsonPath('data.name', 'Ana Souza')
            ->assertJsonPath('data.email', 'ana@luxclin.app.br')
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.job_title', 'Dermatologista')
            ->assertJsonPath('data.council_registration', 'CRM 999');

        $fresh = $this->professional->fresh();

        expect($fresh->name)->toBe('Ana Souza')
            ->and($fresh->email)->toBe('ana@luxclin.app.br')
            ->and($fresh->is_active)->toBeTrue()
            ->and(DB::table('professional_profiles')->where('user_id', $fresh->id)->first(['job_title', 'council_registration']))
            ->toEqual((object) ['job_title' => 'Dermatologista', 'council_registration' => 'CRM 999']);
    });

    it('substitui só os vínculos ativos do alvo, preservando o vínculo inativo dele e o do colega no mesmo procedimento', function (): void {
        $kept = updateProcedure($this->clinic);
        $removed = updateProcedure($this->clinic);
        $added = updateProcedure($this->clinic);
        $inactive = updateProcedure($this->clinic, active: false);
        $this->professional->proceduresAsProfessional()->attach([$kept->id, $removed->id, $inactive->id]);

        $colleague = User::factory()->professional($this->clinic)->create(['is_active' => true]);
        $colleague->proceduresAsProfessional()->attach([$removed->id, $inactive->id]);

        Passport::actingAs($this->admin);

        $response = $this->putJson("/api/v1/professionals/{$this->professional->id}", updatePayload([
            'procedure_ids' => [$kept->id, $added->id],
        ]))->assertOk();

        expect(sortedIds(...$response->json('data.procedure_ids')))->toBe(sortedIds($kept->id, $added->id))
            ->and(linkedProcedureIds($this->professional))->toBe(sortedIds($kept->id, $added->id, $inactive->id))
            ->and(linkedProcedureIds($colleague))->toBe(sortedIds($removed->id, $inactive->id));
    });

    it('remove todos os vínculos ativos quando procedure_ids é omitido, mantendo o inativo', function (): void {
        $active = updateProcedure($this->clinic);
        $inactive = updateProcedure($this->clinic, active: false);
        $this->professional->proceduresAsProfessional()->attach([$active->id, $inactive->id]);

        Passport::actingAs($this->admin);

        $payload = updatePayload();
        unset($payload['procedure_ids']);

        $this->putJson("/api/v1/professionals/{$this->professional->id}", $payload)
            ->assertOk()
            ->assertJsonPath('data.procedure_ids', []);

        expect(linkedProcedureIds($this->professional))->toBe([$inactive->id]);
    });

    it('deixa o owner com perfil sem função editar a si mesmo, gravando a função', function (): void {
        $owner = updateMember($this->clinic, 'owner');
        ProfessionalProfile::factory()->create(['user_id' => $owner->id, 'clinic_id' => $this->clinic->id, 'job_title' => null]);

        Passport::actingAs($owner);

        $this->putJson("/api/v1/professionals/{$owner->id}", updatePayload())
            ->assertOk()
            ->assertJsonPath('data.is_owner', true)
            ->assertJsonPath('data.job_title', 'Dermatologista');

        expect(DB::table('professional_profiles')->where('user_id', $owner->id)->where('clinic_id', $this->clinic->id)->value('job_title'))
            ->toBe('Dermatologista');
    });

    it('edita quem tem perfil profissional com papel de recepcionista sem trocar o papel, mesmo com role no corpo', function (): void {
        $receptionist = User::factory()->professional($this->clinic, ClinicRole::Receptionist)->create(['is_active' => true]);

        Passport::actingAs($this->admin);

        $this->putJson("/api/v1/professionals/{$receptionist->id}", updatePayload(['role' => 'admin']))
            ->assertOk()
            ->assertJsonPath('data.name', 'Ana Souza')
            ->assertJsonPath('data.job_title', 'Dermatologista')
            ->assertJsonPath('data.role', 'receptionist');

        expect(DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_has_roles.model_uuid', $receptionist->id)
            ->pluck('roles.name')
            ->all())->toBe(['receptionist']);
    });

    it('deixa o admin editar o owner', function (): void {
        $owner = User::factory()->professional($this->clinic, ClinicRole::Owner)->create(['is_active' => true]);

        Passport::actingAs($this->admin);

        $this->putJson("/api/v1/professionals/{$owner->id}", updatePayload())
            ->assertOk()
            ->assertJsonPath('data.name', 'Ana Souza');
    });
});

describe('PUT /api/v1/professionals/{id} — status', function (): void {
    it('responde 403 a quem muda o status do owner ou o próprio, sem alterar o alvo', function (string $actor, Closure $body): void {
        $owner = User::factory()->professional($this->clinic, ClinicRole::Owner)->create(['is_active' => true]);

        Passport::actingAs($actor === 'admin' ? $this->admin : $owner);

        $this->putJson("/api/v1/professionals/{$owner->id}", $body(false))
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');

        expect($owner->fresh()->is_active)->toBeTrue()
            ->and($owner->fresh()->name)->not->toBe('Ana Souza');
    })->with([
        'admin desativando o owner, corpo só com o status' => ['admin', fn (bool $isActive) => ['is_active' => $isActive]],
        'owner desativando a si mesmo, corpo completo' => ['owner', fn (bool $isActive) => updatePayload(['is_active' => $isActive])],
    ]);

    it('aceita o owner reenviar só o próprio status atual sem mudar nada nele', function (): void {
        $owner = User::factory()->professional($this->clinic, ClinicRole::Owner)->create(['is_active' => true, 'name' => 'Olga Dias']);

        Passport::actingAs($owner);

        $this->putJson("/api/v1/professionals/{$owner->id}", ['is_active' => true])
            ->assertOk()
            ->assertJsonPath('data.name', 'Olga Dias')
            ->assertJsonPath('data.is_active', true)
            ->assertJsonMissingPath('data.flagged_for_review');

        expect($owner->fresh()->only(['name', 'is_active']))->toBe(['name' => 'Olga Dias', 'is_active' => true]);
    });

    it('trata o status com outro campo junto como substituição completa, recusando a falta de função sem gravar nada', function (): void {
        Passport::actingAs($this->admin);

        $this->putJson("/api/v1/professionals/{$this->professional->id}", ['is_active' => false, 'name' => 'Xavier Neto'])
            ->assertUnprocessable()
            ->assertJsonPath('details.job_title', ['A função é obrigatória.']);

        expect($this->professional->fresh()->only(['name', 'is_active']))->toBe(['name' => 'Ana Lima', 'is_active' => true]);
    });

    it('aceita o admin reenviar o status atual do owner no corpo completo', function (): void {
        $owner = User::factory()->professional($this->clinic, ClinicRole::Owner)->create(['is_active' => true]);

        Passport::actingAs($this->admin);

        $this->putJson("/api/v1/professionals/{$owner->id}", updatePayload(['is_active' => true]))
            ->assertOk()
            ->assertJsonPath('data.name', 'Ana Souza')
            ->assertJsonMissingPath('data.flagged_for_review');
    });

    it('recusa com 422 is_active que não é booleano, apontando só o status', function (mixed $value, Closure $body): void {
        Passport::actingAs($this->admin);

        $response = $this->putJson("/api/v1/professionals/{$this->professional->id}", $body($value))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonValidationErrors('is_active', 'details');

        expect(array_keys($response->json('details')))->toBe(['is_active'])
            ->and($this->professional->fresh()->is_active)->toBeTrue();
    })->with([
        'texto no corpo só com o status' => ['abc', fn (mixed $value) => ['is_active' => $value]],
        'nulo no corpo completo' => [null, fn (mixed $value) => updatePayload(['is_active' => $value])],
    ]);
});

describe('PUT /api/v1/professionals/{id} — alvo inexistente para quem edita', function (): void {
    it('responde 404 com o envelope padrão sem alterar o alvo', function (Closure $target): void {
        $targetId = $target($this);

        Passport::actingAs($this->admin);

        $this->putJson("/api/v1/professionals/{$targetId}", updatePayload())
            ->assertNotFound()
            ->assertExactJson(['error' => true, 'code' => 'NOT_FOUND', 'message' => 'Recurso não encontrado.']);

        expect(User::query()->where('name', 'Ana Souza')->exists())->toBeFalse();
    })->with([
        'profissional de outra clínica' => [fn ($test) => User::factory()->professional(Clinic::factory()->create())->create(['is_active' => true])->id],
        'recepcionista sem perfil' => [fn ($test) => updateMember($test->clinic, 'receptionist')->id],
        'profissional sem perfil' => [fn ($test) => updateMember($test->clinic, 'professional')->id],
        'owner sem perfil' => [fn ($test) => updateMember($test->clinic, 'owner')->id],
        'id que não é uuid' => [fn ($test) => '123'],
    ]);
});

describe('PUT /api/v1/professionals/{id} — quem gere profissionais sem gerir usuários nem ser owner', function (): void {
    beforeEach(function (): void {
        $this->teamManager = updateMember($this->clinic, 'receptionist');
        $this->teamManager->givePermissionTo('professionals.manage');
    });

    it('responde 403 a quem renomeia o owner, sem alterar o alvo', function (): void {
        $owner = User::factory()->professional($this->clinic, ClinicRole::Owner)->create(['is_active' => true, 'name' => 'Olga Dias']);

        Passport::actingAs($this->teamManager);

        $this->putJson("/api/v1/professionals/{$owner->id}", updatePayload())
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');

        expect($owner->fresh()->name)->toBe('Olga Dias');
    });

    it('recusa com 422 a desativação do último admin ativo, mantendo-o ativo', function (Closure $body): void {
        $this->admin->update(['is_active' => false]);
        $lastAdmin = User::factory()->professional($this->clinic, ClinicRole::Admin)->create(['is_active' => true]);

        Passport::actingAs($this->teamManager);

        $this->putJson("/api/v1/professionals/{$lastAdmin->id}", $body())
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonPath('details.is_active', ['A clínica deve ter ao menos 1 admin ativo.']);

        expect($lastAdmin->fresh()->is_active)->toBeTrue();
    })->with([
        'corpo só com o status' => [fn (): array => ['is_active' => false]],
        'corpo completo' => [fn (): array => updatePayload(['is_active' => false])],
    ]);
});
