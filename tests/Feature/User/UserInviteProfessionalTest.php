<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\User;
use App\Notifications\InviteUserNotification;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Repositories\Eloquent\UserRepository;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\WeeklyScheduleFixtures;

uses(RefreshDatabase::class);

const INVITE_EMAIL = 'convidada@luxclin.app.br';

function inviteMember(Clinic $clinic, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

function invitePayload(array $overrides = []): array
{
    return [
        'name' => 'Carla Souza',
        'email' => INVITE_EMAIL,
        'role' => 'professional',
        'job_title' => 'Biomédica esteta',
        'council_registration' => 'CRBM 54321',
        'procedure_ids' => [],
        ...$overrides,
    ];
}

function invitedLeftNoTrace(): bool
{
    return ! User::withTrashed()->where('email', INVITE_EMAIL)->exists()
        && DB::table('professional_profiles')->count() === test()->profilesBefore
        && DB::table('procedure_professional')->count() === test()->linksBefore;
}

function listedProfessionalIds(): array
{
    return collect(test()->getJson('/api/v1/professionals')->assertOk()->json('data'))->pluck('id')->all();
}

beforeEach(function (): void {
    Notification::fake();
    Carbon::setTestNow('2026-08-04 12:00:00');

    WeeklyScheduleFixtures::boot($this);

    $this->admin = inviteMember($this->clinic, 'admin');
    $this->owner = inviteMember($this->clinic, 'owner');
    $this->secondProcedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);

    $this->profilesBefore = DB::table('professional_profiles')->count();
    $this->linksBefore = DB::table('procedure_professional')->count();
});

describe('POST /api/v1/users — convite de profissional', function (): void {
    it('cria o profissional com perfil e dois procedimentos, e ele passa a aparecer em profissionais, nos dois procedimentos e na disponibilidade', function (): void {
        Passport::actingAs($this->admin);

        $id = $this->postJson('/api/v1/users', invitePayload([
            'procedure_ids' => [$this->procedure->id, $this->secondProcedure->id],
        ]))
            ->assertCreated()
            ->assertJsonPath('data.email', INVITE_EMAIL)
            ->assertJsonPath('data.roles', ['professional'])
            ->assertJsonPath('data.is_professional', true)
            ->json('data.id');

        Notification::assertSentToTimes(User::query()->findOrFail($id), InviteUserNotification::class, 1);

        $listed = collect($this->getJson('/api/v1/professionals')->assertOk()->json('data'))->firstWhere('id', $id);

        expect($listed['job_title'] ?? null)->toBe('Biomédica esteta')
            ->and($listed['council_registration'] ?? null)->toBe('CRBM 54321');

        Passport::actingAs($this->receptionist);

        foreach ([$this->procedure, $this->secondProcedure] as $procedure) {
            $offered = collect($this->getJson("/api/v1/procedures/{$procedure->id}/professionals")->assertOk()->json('data'))->pluck('id');

            expect($offered)->toContain($id);
        }

        $slots = $this->getJson('/api/v1/appointments/availability?'.http_build_query([
            'professional_id' => $id,
            'procedure_id' => $this->procedure->id,
            'date' => '2026-08-10',
        ]))->assertOk()->json('data');

        expect($slots)->toContain('2026-08-10T11:00:00.000000Z');
    });

    it('recusa com 422 em job_title o profissional sem função, sem criar usuário, perfil, vínculos nem convite', function (): void {
        Passport::actingAs($this->admin);

        $this->postJson('/api/v1/users', invitePayload([
            'job_title' => null,
            'procedure_ids' => [$this->procedure->id],
        ]))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonPath('details.job_title', ['A função é obrigatória.']);

        expect(invitedLeftNoTrace())->toBeTrue();
        Notification::assertNothingSent();
    });

    it('devolve nos campos de perfil os mesmos erros do cadastro de profissional, sem criar nada', function (Closure $overrides, string $field): void {
        $otherClinicProcedure = Procedure::factory()->create(['clinic_id' => Clinic::factory()->create()->id, 'is_active' => true]);
        $inactive = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => false]);
        $payload = invitePayload($overrides($this->procedure->id, $inactive->id, $otherClinicProcedure->id));

        Passport::actingAs($this->admin);

        $fromUsers = $this->postJson('/api/v1/users', $payload)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->json('details');

        expect(invitedLeftNoTrace())->toBeTrue();

        $fromProfessionals = $this->postJson('/api/v1/professionals', $payload)->assertUnprocessable()->json('details');

        expect($fromUsers)->toHaveKey($field)
            ->and($fromUsers)->toBe($fromProfessionals);
    })->with([
        'função com 81 caracteres' => [fn () => ['job_title' => str_repeat('a', 81)], 'job_title'],
        'registro com 41 caracteres' => [fn () => ['council_registration' => str_repeat('c', 41)], 'council_registration'],
        'procedimento inativo' => [fn (string $active, string $inactive) => ['procedure_ids' => [$inactive]], 'procedure_ids.0'],
        'procedimento de outra clínica depois de um válido' => [fn (string $active, string $inactive, string $foreign) => ['procedure_ids' => [$active, $foreign]], 'procedure_ids.1'],
    ]);

    it('desfaz usuário, perfil e convite quando a gravação dos procedimentos falha na mesma transação', function (): void {
        $this->app->bind(UserRepositoryInterface::class, fn () => new class extends UserRepository
        {
            public function syncActiveProceduresAsProfessional(User $professional, array $procedureIds): void
            {
                throw new RuntimeException('falha simulada nos vínculos');
            }
        });

        $this->withoutExceptionHandling();
        Passport::actingAs($this->admin);

        expect(fn () => $this->postJson('/api/v1/users', invitePayload(['procedure_ids' => [$this->procedure->id]])))
            ->toThrow(RuntimeException::class, 'falha simulada nos vínculos');

        expect(invitedLeftNoTrace())->toBeTrue();
        Notification::assertNothingSent();
    });
});

describe('POST /api/v1/users — papéis que não atendem', function (): void {
    it('cria sem perfil e ignora os campos de perfil para admin e recepção', function (string $role, array $profileFields): void {
        Passport::actingAs($this->owner);

        $id = $this->postJson('/api/v1/users', invitePayload(['role' => $role, ...$profileFields]))
            ->assertCreated()
            ->assertJsonPath('data.roles', [$role])
            ->assertJsonPath('data.is_professional', false)
            ->json('data.id');

        expect(DB::table('professional_profiles')->where('user_id', $id)->exists())->toBeFalse()
            ->and(DB::table('procedure_professional')->where('user_id', $id)->exists())->toBeFalse()
            ->and(listedProfessionalIds())->not->toContain($id);
    })->with(['admin', 'receptionist'])->with([
        'campos válidos e is_professional' => [fn () => ['procedure_ids' => [$this->procedure->id], 'is_professional' => true]],
        'campos inválidos' => [fn () => ['job_title' => str_repeat('a', 81), 'council_registration' => ['x'], 'procedure_ids' => ['nao-uuid'], 'is_professional' => 'talvez']],
    ]);
});

describe('POST /api/v1/users — owner que atende', function (): void {
    it('cria o owner com perfil quando is_professional é verdadeiro, e ele aparece em profissionais', function (): void {
        Passport::actingAs($this->owner);

        $id = $this->postJson('/api/v1/users', invitePayload([
            'role' => 'owner',
            'is_professional' => true,
            'procedure_ids' => [$this->procedure->id],
        ]))
            ->assertCreated()
            ->assertJsonPath('data.roles', ['owner'])
            ->assertJsonPath('data.is_professional', true)
            ->json('data.id');

        expect(listedProfessionalIds())->toContain($id)
            ->and(DB::table('procedure_professional')->where('user_id', $id)->pluck('procedure_id')->all())->toBe([$this->procedure->id]);
    });

    it('cria o owner sem perfil quando is_professional não é verdadeiro, mesmo com função informada', function (array $flag): void {
        Passport::actingAs($this->owner);

        $id = $this->postJson('/api/v1/users', invitePayload(['role' => 'owner', ...$flag]))
            ->assertCreated()
            ->assertJsonPath('data.is_professional', false)
            ->json('data.id');

        expect(DB::table('professional_profiles')->where('user_id', $id)->exists())->toBeFalse()
            ->and(listedProfessionalIds())->not->toContain($id);
    })->with([
        'flag omitida' => [[]],
        'flag falsa' => [['is_professional' => false]],
    ]);

    it('recusa com 422 em job_title o owner com is_professional verdadeiro e sem função, sem criar nada', function (): void {
        Passport::actingAs($this->owner);

        $this->postJson('/api/v1/users', invitePayload(['role' => 'owner', 'is_professional' => true, 'job_title' => null]))
            ->assertUnprocessable()
            ->assertJsonPath('details.job_title', ['A função é obrigatória.']);

        expect(invitedLeftNoTrace())->toBeTrue();
        Notification::assertNothingSent();
    });

    it('responde 403 a quem não é owner convidando owner que atende, sem criar nada', function (): void {
        Passport::actingAs($this->admin);

        $this->postJson('/api/v1/users', invitePayload(['role' => 'owner', 'is_professional' => true]))
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');

        expect(invitedLeftNoTrace())->toBeTrue();
        Notification::assertNothingSent();
    });
});

it('recusa com 422 em role o papel desconhecido', function (): void {
    Passport::actingAs($this->owner);

    $this->postJson('/api/v1/users', invitePayload(['role' => 'gerente']))
        ->assertUnprocessable()
        ->assertJsonPath('details.role', ['Papel inválido. Use owner, admin, professional ou receptionist.']);

    expect(invitedLeftNoTrace())->toBeTrue();
});

describe('is_professional nas leituras', function (): void {
    it('GET /api/v1/users marca quem tem perfil carregando os perfis numa consulta só, qualquer que seja o tamanho da página', function (): void {
        $withoutProfile = inviteMember($this->clinic, 'professional');

        Passport::actingAs($this->admin);

        $queries = 0;
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries += str_contains($query->sql, 'from "professional_profiles"') ? 1 : 0;
        });

        $countQueries = function () use (&$queries): array {
            $queries = 0;
            $data = $this->getJson('/api/v1/users')->assertOk()->json('data');

            return [$queries, collect($data)->pluck('is_professional', 'id')];
        };

        [$queriesBefore, $flags] = $countQueries();

        expect($flags[$this->professional->id])->toBeTrue()
            ->and($flags[$withoutProfile->id])->toBeFalse()
            ->and($flags[$this->admin->id])->toBeFalse();

        User::factory()->count(3)->professional($this->clinic)->create(['is_active' => true]);

        [$queriesAfter, $flagsAfter] = $countQueries();

        expect($flagsAfter)->toHaveCount($flags->count() + 3)
            ->and($queriesBefore)->toBe(1)
            ->and($queriesAfter)->toBe(1);
    });

    it('GET /api/v1/me traz is_professional de quem está logado', function (string $who, bool $expected): void {
        Passport::actingAs($this->{$who});

        $this->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.is_professional', $expected);
    })->with([
        'profissional com perfil' => ['professional', true],
        'owner sem perfil' => ['owner', false],
    ]);
});
