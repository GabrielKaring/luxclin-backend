<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\ClinicRole;
use App\Enums\OnboardingStep;
use App\Enums\PermissionName;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Equipment;
use App\Models\Procedure;
use App\Models\Room;
use App\Models\User;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\RoleRepositoryInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\WeeklyScheduleFixtures;

uses(RefreshDatabase::class);

const SETUP_GUIDE_URL = '/api/v1/clinic/setup-guide';

const SETUP_GUIDE_KEYS = ['clinic', 'team', 'rooms', 'procedures', 'patients', 'appointments'];

function setupGuideMember(Clinic $clinic, ?string $role, array $attributes = []): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true, ...$attributes]);

    if ($role !== null) {
        $user->assignRole($role);
    }

    return $user;
}

/**
 * @param  list<string>  $completed
 * @return list<array{key: string, completed: bool}>
 */
function setupGuideSteps(array $completed = []): array
{
    return array_map(
        fn (string $key): array => ['key' => $key, 'completed' => in_array($key, $completed, true)],
        SETUP_GUIDE_KEYS,
    );
}

function setupGuideAppointment(Clinic $clinic, array $attributes = []): Appointment
{
    return Appointment::factory()->create([
        'clinic_id' => $clinic->id,
        'client_id' => User::factory()->create()->id,
        'professional_id' => User::factory()->create()->id,
        ...$attributes,
    ]);
}

function setupGuideCompleteEverything(Clinic $clinic): void
{
    $clinic->forceFill(['clinic_settings_confirmed_at' => now()])->save();
    User::factory()->professional($clinic)->create(['is_active' => true]);
    setupGuideMember($clinic, 'client');
    Room::factory()->create(['clinic_id' => $clinic->id]);
    Equipment::factory()->create(['clinic_id' => $clinic->id]);
    Procedure::factory()->create(['clinic_id' => $clinic->id]);
    setupGuideAppointment($clinic);
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-10-08 14:03:12');

    $this->clinic = Clinic::factory()->create();
    $this->owner = setupGuideMember($this->clinic, 'owner');
    setupGuideMember($this->clinic, 'admin');
    setupGuideMember($this->clinic, 'receptionist');
});

describe('GET /api/v1/clinic/setup-guide — passos', function (): void {
    it('devolve os seis passos pendentes, na ordem fixa e sem data de conclusão, à clínica nova cuja equipe só tem owner, admin e recepção', function (): void {
        Passport::actingAs($this->owner);

        $this->getJson(SETUP_GUIDE_URL)
            ->assertOk()
            ->assertExactJson(['data' => ['completed_at' => null, 'steps' => setupGuideSteps()]]);
    });

    it('conclui só o passo cuja regra foi satisfeita', function (Closure $arrange, string $step): void {
        $arrange($this->clinic);

        Passport::actingAs($this->owner);

        $this->getJson(SETUP_GUIDE_URL)
            ->assertOk()
            ->assertJsonPath('data.steps', setupGuideSteps([$step]));
    })->with([
        'clinic pelo fim do primeiro acesso' => [fn (Clinic $c) => $c->update(['onboarding_completed_at' => now()]), 'clinic'],
        'clinic pela confirmação em Configurações' => [fn (Clinic $c) => $c->forceFill(['clinic_settings_confirmed_at' => now()])->save(), 'clinic'],
        'team com profissional ativo' => [fn (Clinic $c) => User::factory()->professional($c)->create(['is_active' => true]), 'team'],
        'team com profissional convidado que ainda não aceitou' => [fn (Clinic $c) => User::factory()->professional($c)->create(['is_active' => true, 'email_verified_at' => null]), 'team'],
        'team com recepcionista com perfil profissional' => [fn (Clinic $c) => User::factory()->professional($c, ClinicRole::Receptionist)->create(['is_active' => true]), 'team'],
        'rooms com sala e equipamento ativos' => [function (Clinic $c): void {
            Room::factory()->create(['clinic_id' => $c->id]);
            Equipment::factory()->create(['clinic_id' => $c->id]);
        }, 'rooms'],
        'procedures com procedimento inativo' => [fn (Clinic $c) => Procedure::factory()->create(['clinic_id' => $c->id, 'is_active' => false]), 'procedures'],
        'patients com paciente da clínica' => [fn (Clinic $c) => setupGuideMember($c, 'client'), 'patients'],
        'appointments com agendamento cancelado' => [fn (Clinic $c) => setupGuideAppointment($c, ['status' => AppointmentStatus::Cancelled, 'cancelled_at' => now()]), 'appointments'],
    ]);

    it('mantém pendente o passo cujo registro está inativo ou removido', function (Closure $arrange): void {
        $arrange($this->clinic);

        Passport::actingAs($this->owner);

        $this->getJson(SETUP_GUIDE_URL)
            ->assertOk()
            ->assertJsonPath('data.steps', setupGuideSteps());
    })->with([
        'profissional inativo' => [fn (Clinic $c) => User::factory()->professional($c)->create(['is_active' => false])],
        'profissional removido' => [fn (Clinic $c) => User::factory()->professional($c)->create(['is_active' => true])->delete()],
        'owner com perfil profissional' => [fn (Clinic $c) => User::factory()->professional($c, ClinicRole::Owner)->create(['is_active' => true])],
        'profissional sem perfil' => [fn (Clinic $c) => setupGuideMember($c, 'professional')],
        'sala ativa sem equipamento' => [fn (Clinic $c) => Room::factory()->create(['clinic_id' => $c->id])],
        'sala inativa com equipamento ativo' => [function (Clinic $c): void {
            Room::factory()->create(['clinic_id' => $c->id, 'is_active' => false]);
            Equipment::factory()->create(['clinic_id' => $c->id]);
        }],
        'equipamento inativo com sala ativa' => [function (Clinic $c): void {
            Room::factory()->create(['clinic_id' => $c->id]);
            Equipment::factory()->create(['clinic_id' => $c->id, 'is_active' => false]);
        }],
        'sala removida com equipamento ativo' => [function (Clinic $c): void {
            Room::factory()->create(['clinic_id' => $c->id])->delete();
            Equipment::factory()->create(['clinic_id' => $c->id]);
        }],
        'procedimento removido' => [fn (Clinic $c) => Procedure::factory()->create(['clinic_id' => $c->id])->delete()],
        'paciente removido' => [fn (Clinic $c) => setupGuideMember($c, 'client')->delete()],
        'agendamento removido' => [fn (Clinic $c) => setupGuideAppointment($c)->delete()],
    ]);

    it('não acende passo nem grava conclusão na clínica a partir do que outra clínica concluiu', function (): void {
        $other = Clinic::factory()->create();
        $otherOwner = setupGuideMember($other, 'owner');
        setupGuideCompleteEverything($other);

        Passport::actingAs($otherOwner);
        $this->getJson(SETUP_GUIDE_URL)
            ->assertOk()
            ->assertExactJson(['data' => ['completed_at' => '2026-10-08T14:03:12.000000Z', 'steps' => setupGuideSteps(SETUP_GUIDE_KEYS)]]);

        Passport::actingAs($this->owner);
        $this->getJson(SETUP_GUIDE_URL)
            ->assertOk()
            ->assertExactJson(['data' => ['completed_at' => null, 'steps' => setupGuideSteps()]]);

        expect($this->clinic->fresh()->setup_guide_completed_at)->toBeNull();
    });

    it('devolve a data de conclusão gravada em ISO 8601 UTC com microssegundos', function (): void {
        $this->clinic->forceFill(['setup_guide_completed_at' => Carbon::parse('2026-10-01 09:15:30', 'UTC')])->save();

        Passport::actingAs($this->owner);

        $this->getJson(SETUP_GUIDE_URL)
            ->assertOk()
            ->assertJsonPath('data.completed_at', '2026-10-01T09:15:30.000000Z');
    });
});

describe('GET /api/v1/clinic/setup-guide — conclusão', function (): void {
    it('grava o instante atual e o devolve quando os seis passos ficam concluídos', function (): void {
        setupGuideCompleteEverything($this->clinic);

        Passport::actingAs($this->owner);

        $this->getJson(SETUP_GUIDE_URL)
            ->assertOk()
            ->assertExactJson(['data' => ['completed_at' => '2026-10-08T14:03:12.000000Z', 'steps' => setupGuideSteps(SETUP_GUIDE_KEYS)]]);

        expect($this->clinic->fresh()->setup_guide_completed_at?->toDateTimeString())->toBe('2026-10-08 14:03:12');
    });

    it('não sobrescreve a data de conclusão numa chamada posterior', function (): void {
        setupGuideCompleteEverything($this->clinic);
        Passport::actingAs($this->owner);
        $this->getJson(SETUP_GUIDE_URL)->assertOk();

        Carbon::setTestNow('2026-10-08 15:00:12');

        $this->getJson(SETUP_GUIDE_URL)
            ->assertOk()
            ->assertJsonPath('data.completed_at', '2026-10-08T14:03:12.000000Z');

        expect($this->clinic->fresh()->setup_guide_completed_at?->toDateTimeString())->toBe('2026-10-08 14:03:12');
    });

    it('reabre só o passo cujo único registro foi removido e mantém a data de conclusão', function (string $model, string $step): void {
        setupGuideCompleteEverything($this->clinic);
        Passport::actingAs($this->owner);
        $this->getJson(SETUP_GUIDE_URL)->assertOk();

        Carbon::setTestNow('2026-10-08 15:00:12');
        $model === User::class
            ? User::role('client')->where('clinic_id', $this->clinic->id)->sole()->delete()
            : $model::query()->where('clinic_id', $this->clinic->id)->sole()->delete();

        $this->getJson(SETUP_GUIDE_URL)
            ->assertOk()
            ->assertExactJson(['data' => [
                'completed_at' => '2026-10-08T14:03:12.000000Z',
                'steps' => setupGuideSteps(array_values(array_diff(SETUP_GUIDE_KEYS, [$step]))),
            ]]);

        expect($this->clinic->fresh()->setup_guide_completed_at?->toDateTimeString())->toBe('2026-10-08 14:03:12');
    })->with([
        'procedimento' => [Procedure::class, 'procedures'],
        'paciente' => [User::class, 'patients'],
        'agendamento' => [Appointment::class, 'appointments'],
    ]);

    it('não grava a conclusão com cinco passos concluídos e o de agendamentos pendente', function (): void {
        setupGuideCompleteEverything($this->clinic);
        Appointment::query()->where('clinic_id', $this->clinic->id)->delete();

        Passport::actingAs($this->owner);

        $this->getJson(SETUP_GUIDE_URL)
            ->assertOk()
            ->assertJsonPath('data.completed_at', null);

        expect($this->clinic->fresh()->setup_guide_completed_at)->toBeNull();
    });

    it('grava a conclusão também na clínica com teste gratuito vencido', function (): void {
        $clinic = Clinic::factory()->trialExpired()->create();
        $owner = setupGuideMember($clinic, 'owner');
        setupGuideCompleteEverything($clinic);

        Passport::actingAs($owner);

        $this->getJson(SETUP_GUIDE_URL)
            ->assertOk()
            ->assertJsonPath('data.completed_at', '2026-10-08T14:03:12.000000Z');

        expect($clinic->fresh()->setup_guide_completed_at?->toDateTimeString())->toBe('2026-10-08 14:03:12');
    });

    it('devolve a data já persistida, sem sobrescrevê-la, quando outra gravação chegou antes', function (): void {
        $this->clinic->forceFill(['setup_guide_completed_at' => Carbon::parse('2026-10-08 09:00:00', 'UTC')])->save();

        $persisted = app(ClinicRepositoryInterface::class)
            ->markSetupGuideCompleted($this->clinic->id, Carbon::parse('2026-10-08 15:00:00', 'UTC'));

        expect($persisted?->toDateTimeString())->toBe('2026-10-08 09:00:00')
            ->and($this->clinic->fresh()->setup_guide_completed_at?->toDateTimeString())->toBe('2026-10-08 09:00:00');
    });
});

describe('GET /api/v1/clinic/setup-guide — acesso', function (): void {
    it('recusa com 403 FORBIDDEN o papel sem settings.view-clinic', function (?string $role): void {
        Passport::actingAs(setupGuideMember($this->clinic, $role));

        $this->getJson(SETUP_GUIDE_URL)
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN')
            ->assertJsonPath('message', 'Acesso negado.');
    })->with(['paciente' => ['client'], 'sem papel' => [null]]);

    it('recusa com 403 FORBIDDEN o papel de equipe cuja clínica revogou settings.view-clinic', function (): void {
        $receptionist = setupGuideMember($this->clinic, 'receptionist');
        app(RoleRepositoryInterface::class)->syncPermissions(
            Role::query()->where('clinic_id', $this->clinic->id)->where('name', 'receptionist')->sole(),
            [PermissionName::AppointmentsViewAll],
        );
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Passport::actingAs($receptionist->fresh());

        $this->getJson(SETUP_GUIDE_URL)
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN')
            ->assertJsonPath('message', 'Acesso negado.');
    });

    it('responde 200 a todo papel da equipe', function (string $role): void {
        Passport::actingAs(setupGuideMember($this->clinic, $role));

        $this->getJson(SETUP_GUIDE_URL)
            ->assertOk()
            ->assertJsonPath('data.steps.*.key', SETUP_GUIDE_KEYS);
    })->with(['owner', 'admin', 'professional', 'receptionist']);

    it('responde 200 à clínica com teste gratuito vencido', function (): void {
        $clinic = Clinic::factory()->trialExpired()->create();

        Passport::actingAs(setupGuideMember($clinic, 'owner'));

        $this->getJson(SETUP_GUIDE_URL)->assertOk();
    });

    it('recusa com 403 ONBOARDING_INCOMPLETE a clínica que não concluiu o cadastro', function (): void {
        $clinic = Clinic::factory()->create(['onboarding_step' => OnboardingStep::Preferences]);

        Passport::actingAs(setupGuideMember($clinic, 'owner'));

        $this->getJson(SETUP_GUIDE_URL)
            ->assertForbidden()
            ->assertJsonPath('code', 'ONBOARDING_INCOMPLETE')
            ->assertJsonPath('onboarding_step', OnboardingStep::Preferences->value);
    });
});

describe('PUT /api/v1/clinic/settings — confirmação da clínica', function (): void {
    it('grava a confirmação no primeiro salvamento, não a sobrescreve no seguinte e não toca outra clínica', function (): void {
        $other = Clinic::factory()->create();

        Passport::actingAs($this->owner);

        $this->putJson('/api/v1/clinic/settings', ['timezone' => 'America/Manaus', 'business_hours' => WeeklyScheduleFixtures::grid()])
            ->assertOk();

        Carbon::setTestNow('2026-10-08 14:08:12');

        $this->putJson('/api/v1/clinic/settings', ['timezone' => 'America/Sao_Paulo', 'business_hours' => WeeklyScheduleFixtures::grid()])
            ->assertOk();

        expect($this->clinic->fresh()->clinic_settings_confirmed_at?->toDateTimeString())->toBe('2026-10-08 14:03:12')
            ->and($other->fresh()->clinic_settings_confirmed_at)->toBeNull();
    });
});
