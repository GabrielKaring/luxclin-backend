<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\ProfessionalProfile;
use App\Models\User;
use App\Notifications\InviteUserNotification;
use App\Repositories\Contracts\ProfessionalProfileRepositoryInterface;
use App\Services\Mail\Contracts\MxResolverInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

function storeMember(Clinic $clinic, string $role, array $attributes = []): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create([...$attributes, 'clinic_id' => $clinic->id, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

function storePayload(array $overrides = []): array
{
    return [
        'name' => 'Ana Lima',
        'email' => 'ana@luxclin.app.br',
        'job_title' => 'Biomédica esteta',
        'council_registration' => 'CRBM 12345',
        'procedure_ids' => [],
        ...$overrides,
    ];
}

function roleNamesInClinic(string $userId, string $clinicId): array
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
    $this->admin = storeMember($this->clinic, 'admin');
});

describe('POST /api/v1/professionals — cadastro', function (): void {
    it('cria o profissional ativo com papel na clínica, perfil e vínculos, envia um convite e responde 201', function (): void {
        $facial = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);

        app(PermissionRegistrar::class)->setPermissionsTeamId(Clinic::factory()->create()->id);
        Passport::actingAs($this->admin);

        $response = $this->postJson('/api/v1/professionals', storePayload(['procedure_ids' => [$facial->id]]))
            ->assertCreated()
            ->assertJsonPath('data.name', 'Ana Lima')
            ->assertJsonPath('data.email', 'ana@luxclin.app.br')
            ->assertJsonPath('data.is_owner', false)
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.pending_activation', true)
            ->assertJsonPath('data.job_title', 'Biomédica esteta')
            ->assertJsonPath('data.council_registration', 'CRBM 12345')
            ->assertJsonPath('data.procedure_ids', [$facial->id])
            ->assertJsonPath('data.upcoming_appointments_count', 0);

        $created = User::query()->findOrFail($response->json('data.id'));

        expect($created->clinic_id)->toBe($this->clinic->id)
            ->and($created->is_active)->toBeTrue()
            ->and(roleNamesInClinic($created->id, $this->clinic->id))->toBe(['professional'])
            ->and(DB::table('professional_profiles')->where('user_id', $created->id)->where('clinic_id', $this->clinic->id)->count())->toBe(1)
            ->and(DB::table('procedure_professional')->where('user_id', $created->id)->pluck('procedure_id')->all())->toBe([$facial->id]);

        Notification::assertSentToTimes($created, InviteUserNotification::class, 1);
    });

    it('aceita, para o owner, os valores no limite máximo e o nome de 2 caracteres', function (): void {
        Passport::actingAs(storeMember($this->clinic, 'owner'));

        $this->postJson('/api/v1/professionals', storePayload([
            'name' => 'Al',
            'job_title' => str_repeat('a', 80),
            'council_registration' => str_repeat('c', 40),
        ]))->assertCreated();
    });

    it('recusa com 422 o e-mail já usado por conta ativa, mesmo com maiúsculas, sem criar nem convidar', function (): void {
        storeMember($this->clinic, 'receptionist', ['email' => 'ana@luxclin.app.br']);

        Passport::actingAs($this->admin);

        $this->postJson('/api/v1/professionals', storePayload(['email' => 'ANA@Luxclin.app.br']))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonPath('details.email', ['E-mail já está em uso.']);

        expect(User::query()->where('name', 'Ana Lima')->exists())->toBeFalse();
        Notification::assertNothingSent();
    });

    it('recusa com 422 o e-mail já usado por conta removida, mesmo com maiúsculas, sem criar nem convidar', function (): void {
        storeMember($this->clinic, 'receptionist', ['email' => 'ana@luxclin.app.br'])->delete();

        Passport::actingAs($this->admin);

        $this->postJson('/api/v1/professionals', storePayload(['email' => 'ANA@Luxclin.app.br']))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonPath('details.email', ['E-mail já está em uso.']);

        expect(User::query()->where('name', 'Ana Lima')->exists())->toBeFalse();
        Notification::assertNothingSent();
    });

    it('não grava usuário, papel nem convite quando a gravação do perfil falha', function (): void {
        $this->app->instance(ProfessionalProfileRepositoryInterface::class, new class implements ProfessionalProfileRepositoryInterface
        {
            public function saveForUser(User $user, string $jobTitle, ?string $councilRegistration): ProfessionalProfile
            {
                throw new RuntimeException('falha simulada na gravação do perfil');
            }
        });

        $this->withoutExceptionHandling();
        Passport::actingAs($this->admin);

        expect(fn () => $this->postJson('/api/v1/professionals', storePayload()))
            ->toThrow(RuntimeException::class, 'falha simulada na gravação do perfil');

        expect(User::withTrashed()->where('email', 'ana@luxclin.app.br')->exists())->toBeFalse();
        Notification::assertNothingSent();
    });
});

describe('POST /api/v1/professionals — validação', function (): void {
    it('recusa com 422 no campo certo, sem criar nem convidar', function (Closure $overrides, string $field, ?string $message): void {
        app(MxResolverInterface::class)->withoutMx('semmx.app.br');

        $otherClinic = Clinic::factory()->create();
        $procedures = [
            'active' => Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true])->id,
            'inactive' => Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => false])->id,
            'otherClinic' => Procedure::factory()->create(['clinic_id' => $otherClinic->id, 'is_active' => true])->id,
        ];

        Passport::actingAs($this->admin);

        $response = $this->postJson('/api/v1/professionals', storePayload($overrides($procedures)))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonValidationErrors([$field], 'details');

        if ($message !== null) {
            expect($response->json('details')[$field])->toBe([$message]);
        }

        expect(User::query()->where('email', 'ana@luxclin.app.br')->exists())->toBeFalse();
        Notification::assertNothingSent();
    })->with([
        'nome ausente' => [fn () => ['name' => null], 'name', 'O nome é obrigatório.'],
        'nome com 1 caractere' => [fn () => ['name' => 'A'], 'name', 'O nome deve ter pelo menos 2 caracteres.'],
        'nome com 256 caracteres' => [fn () => ['name' => str_repeat('a', 256)], 'name', 'O nome pode ter no máximo 255 caracteres.'],
        'e-mail ausente' => [fn () => ['email' => null], 'email', 'O e-mail é obrigatório.'],
        'e-mail malformado' => [fn () => ['email' => 'nao-e-email'], 'email', 'Informe um e-mail válido.'],
        'e-mail de domínio sem MX' => [fn () => ['email' => 'ana@semmx.app.br'], 'email', null],
        'função ausente' => [fn () => ['job_title' => null], 'job_title', 'A função é obrigatória.'],
        'função com 81 caracteres' => [fn () => ['job_title' => str_repeat('a', 81)], 'job_title', 'A função pode ter no máximo 80 caracteres.'],
        'registro com 41 caracteres' => [fn () => ['council_registration' => str_repeat('c', 41)], 'council_registration', 'O registro profissional pode ter no máximo 40 caracteres.'],
        'procedimento que não é uuid' => [fn () => ['procedure_ids' => ['123']], 'procedure_ids.0', null],
        'procedimento repetido' => [fn (array $p) => ['procedure_ids' => [$p['active'], $p['active']]], 'procedure_ids.0', null],
        'procedimento inativo' => [fn (array $p) => ['procedure_ids' => [$p['inactive']]], 'procedure_ids.0', 'Procedimento não encontrado ou inativo.'],
        'procedimento de outra clínica' => [fn (array $p) => ['procedure_ids' => [$p['otherClinic']]], 'procedure_ids.0', 'Procedimento não encontrado ou inativo.'],
        'procedimento inexistente' => [fn () => ['procedure_ids' => ['5d7c3c7e-0000-4000-8000-000000000000']], 'procedure_ids.0', 'Procedimento não encontrado ou inativo.'],
    ]);

    it('confere a lista de procedimentos numa consulta só e aponta apenas o índice do inativo no meio dela', function (): void {
        $ids = [
            Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true])->id,
            Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => false])->id,
            Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true])->id,
            Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true])->id,
        ];

        Passport::actingAs($this->admin);

        $procedureQueries = 0;
        DB::listen(function ($query) use (&$procedureQueries): void {
            $procedureQueries += str_contains($query->sql, 'from "procedures"') ? 1 : 0;
        });

        $response = $this->postJson('/api/v1/professionals', storePayload(['procedure_ids' => $ids]))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR');

        expect($response->json('details'))->toBe(['procedure_ids.1' => ['Procedimento não encontrado ou inativo.']])
            ->and($procedureQueries)->toBe(1);
    });
});
