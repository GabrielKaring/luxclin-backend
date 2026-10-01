<?php

declare(strict_types=1);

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

        $colleague = updateMember($this->clinic, 'professional');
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

    it('deixa o owner sem perfil editar a si mesmo, criando o perfil', function (): void {
        $owner = updateMember($this->clinic, 'owner');

        Passport::actingAs($owner);

        $this->putJson("/api/v1/professionals/{$owner->id}", updatePayload())
            ->assertOk()
            ->assertJsonPath('data.is_owner', true)
            ->assertJsonPath('data.job_title', 'Dermatologista');

        expect(DB::table('professional_profiles')->where('user_id', $owner->id)->where('clinic_id', $this->clinic->id)->value('job_title'))
            ->toBe('Dermatologista');
    });

    it('deixa o admin editar o owner', function (): void {
        $owner = updateMember($this->clinic, 'owner');

        Passport::actingAs($this->admin);

        $this->putJson("/api/v1/professionals/{$owner->id}", updatePayload())
            ->assertOk()
            ->assertJsonPath('data.name', 'Ana Souza');
    });

    it('aceita nome, função e registro no tamanho máximo', function (): void {
        Passport::actingAs($this->admin);

        $this->putJson("/api/v1/professionals/{$this->professional->id}", updatePayload([
            'name' => str_repeat('n', 255),
            'job_title' => str_repeat('f', 80),
            'council_registration' => str_repeat('r', 40),
        ]))->assertOk();
    });

    it('recusa com 422 o campo acima do tamanho máximo com a mensagem em português', function (string $field, int $length, string $message): void {
        Passport::actingAs($this->admin);

        $this->putJson("/api/v1/professionals/{$this->professional->id}", updatePayload([$field => str_repeat('a', $length)]))
            ->assertUnprocessable()
            ->assertJsonPath("details.{$field}", [$message]);

        expect($this->professional->fresh()->name)->toBe('Ana Lima');
    })->with([
        'nome com 256 caracteres' => ['name', 256, 'O nome pode ter no máximo 255 caracteres.'],
        'função com 81 caracteres' => ['job_title', 81, 'A função pode ter no máximo 80 caracteres.'],
        'registro com 41 caracteres' => ['council_registration', 41, 'O registro profissional pode ter no máximo 40 caracteres.'],
    ]);

    it('recusa com 422 a edição sem função', function (): void {
        Passport::actingAs($this->admin);

        $this->putJson("/api/v1/professionals/{$this->professional->id}", updatePayload(['job_title' => null]))
            ->assertUnprocessable()
            ->assertJsonPath('details.job_title', ['A função é obrigatória.']);

        expect(DB::table('professional_profiles')->where('user_id', $this->professional->id)->value('job_title'))->toBe('Esteticista');
    });
});

describe('PUT /api/v1/professionals/{id} — status', function (): void {
    it('responde 403 a quem muda o status do owner ou o próprio, sem alterar o alvo', function (string $actor, Closure $body): void {
        $owner = updateMember($this->clinic, 'owner');

        Passport::actingAs($actor === 'admin' ? $this->admin : $owner);

        $this->putJson("/api/v1/professionals/{$owner->id}", $body(false))
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');

        expect($owner->fresh()->is_active)->toBeTrue()
            ->and($owner->fresh()->name)->not->toBe('Ana Souza');
    })->with([
        'admin desativando o owner' => 'admin',
        'owner desativando a si mesmo' => 'owner',
    ])->with([
        'corpo completo' => [fn (bool $isActive) => updatePayload(['is_active' => $isActive])],
        'corpo só com o status' => [fn (bool $isActive) => ['is_active' => $isActive]],
    ]);

    it('aceita reenviar só o status atual do owner sem mudar nada nele', function (string $actor): void {
        $owner = updateMember($this->clinic, 'owner', ['name' => 'Olga Dias']);

        Passport::actingAs($actor === 'admin' ? $this->admin : $owner);

        $this->putJson("/api/v1/professionals/{$owner->id}", ['is_active' => true])
            ->assertOk()
            ->assertJsonPath('data.name', 'Olga Dias')
            ->assertJsonPath('data.is_active', true)
            ->assertJsonMissingPath('data.flagged_for_review');

        expect($owner->fresh()->only(['name', 'is_active']))->toBe(['name' => 'Olga Dias', 'is_active' => true]);
    })->with(['admin', 'owner']);

    it('trata o status com outro campo junto como substituição completa, recusando a falta de função sem gravar nada', function (): void {
        Passport::actingAs($this->admin);

        $this->putJson("/api/v1/professionals/{$this->professional->id}", ['is_active' => false, 'name' => 'Xavier Neto'])
            ->assertUnprocessable()
            ->assertJsonPath('details.job_title', ['A função é obrigatória.']);

        expect($this->professional->fresh()->only(['name', 'is_active']))->toBe(['name' => 'Ana Lima', 'is_active' => true]);
    });

    it('aceita reenviar o status atual do owner, por quem ele for', function (string $actor): void {
        $owner = updateMember($this->clinic, 'owner');

        Passport::actingAs($actor === 'admin' ? $this->admin : $owner);

        $this->putJson("/api/v1/professionals/{$owner->id}", updatePayload(['is_active' => true]))
            ->assertOk()
            ->assertJsonPath('data.name', 'Ana Souza')
            ->assertJsonMissingPath('data.flagged_for_review');
    })->with(['admin', 'owner']);

    it('recusa com 422 is_active que não é booleano, apontando só o status', function (mixed $value, Closure $body): void {
        Passport::actingAs($this->admin);

        $response = $this->putJson("/api/v1/professionals/{$this->professional->id}", $body($value))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonValidationErrors('is_active', 'details');

        expect(array_keys($response->json('details')))->toBe(['is_active'])
            ->and($this->professional->fresh()->is_active)->toBeTrue();
    })->with([
        'texto' => 'abc',
        'nulo' => null,
    ])->with([
        'corpo completo' => [fn (mixed $value) => updatePayload(['is_active' => $value])],
        'corpo só com o status' => [fn (mixed $value) => ['is_active' => $value]],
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
        'profissional de outra clínica' => [fn ($test) => updateMember(Clinic::factory()->create(), 'professional')->id],
        'owner de outra clínica' => [fn ($test) => updateMember(Clinic::factory()->create(), 'owner')->id],
        'recepcionista da clínica' => [fn ($test) => updateMember($test->clinic, 'receptionist')->id],
        'o próprio admin' => [fn ($test) => $test->admin->id],
        'uuid sem usuário' => [fn ($test) => '5d7c3c7e-0000-4000-8000-000000000000'],
        'id que não é uuid' => [fn ($test) => '123'],
    ]);
});

describe('/api/v1/professionals — escrita restrita a admin e owner', function (): void {
    it('responde 403 a quem não administra a clínica', function (string $role, string $method): void {
        Passport::actingAs(updateMember($this->clinic, $role));

        $uri = $method === 'post' ? '/api/v1/professionals' : "/api/v1/professionals/{$this->professional->id}";

        $this->json($method, $uri, updatePayload(['email' => 'novo@luxclin.app.br']))
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');

        expect($this->professional->fresh()->name)->toBe('Ana Lima')
            ->and(User::query()->where('email', 'novo@luxclin.app.br')->exists())->toBeFalse();
    })->with(['receptionist', 'professional', 'client'])->with(['post', 'put']);

    it('responde 401 sem autenticação', function (string $method): void {
        $uri = $method === 'post' ? '/api/v1/professionals' : "/api/v1/professionals/{$this->professional->id}";

        $this->json($method, $uri, updatePayload(['email' => 'novo@luxclin.app.br']))
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');
    })->with(['post', 'put']);
});
