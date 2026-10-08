<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\OnboardingStep;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Equipment;
use App\Models\Procedure;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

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
    $clinic->update(['clinic_settings_confirmed_at' => now()]);
    setupGuideMember($clinic, 'professional');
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
        'clinic pela confirmação em Configurações' => [fn (Clinic $c) => $c->update(['clinic_settings_confirmed_at' => now()]), 'clinic'],
        'team com profissional ativo' => [fn (Clinic $c) => setupGuideMember($c, 'professional'), 'team'],
        'team com profissional convidado que ainda não aceitou' => [fn (Clinic $c) => setupGuideMember($c, 'professional', ['email_verified_at' => null]), 'team'],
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
        'profissional inativo' => [fn (Clinic $c) => setupGuideMember($c, 'professional', ['is_active' => false])],
        'profissional removido' => [fn (Clinic $c) => setupGuideMember($c, 'professional')->delete()],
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

    it('não acende passo da clínica com o que outra clínica concluiu, e não grava a data de conclusão com os seis passos verdes', function (): void {
        $other = Clinic::factory()->create();
        $otherOwner = setupGuideMember($other, 'owner');
        setupGuideCompleteEverything($other);

        Passport::actingAs($this->owner);
        $this->getJson(SETUP_GUIDE_URL)
            ->assertOk()
            ->assertJsonPath('data.steps', setupGuideSteps());

        Passport::actingAs($otherOwner);
        $this->getJson(SETUP_GUIDE_URL)
            ->assertOk()
            ->assertExactJson(['data' => ['completed_at' => null, 'steps' => setupGuideSteps(SETUP_GUIDE_KEYS)]]);

        expect($other->fresh()->setup_guide_completed_at)->toBeNull();
    });

    it('devolve a data de conclusão gravada em ISO 8601 UTC com microssegundos', function (): void {
        $this->clinic->update(['setup_guide_completed_at' => Carbon::parse('2026-10-01 09:15:30', 'UTC')]);

        Passport::actingAs($this->owner);

        $this->getJson(SETUP_GUIDE_URL)
            ->assertOk()
            ->assertJsonPath('data.completed_at', '2026-10-01T09:15:30.000000Z');
    });
});

describe('GET /api/v1/clinic/setup-guide — acesso', function (): void {
    it('responde 401 UNAUTHENTICATED sem token', function (): void {
        $this->getJson(SETUP_GUIDE_URL)
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED')
            ->assertJsonPath('message', 'Não autenticado.');
    });

    it('recusa com 403 FORBIDDEN quem não é da equipe', function (?string $role): void {
        Passport::actingAs(setupGuideMember($this->clinic, $role));

        $this->getJson(SETUP_GUIDE_URL)
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN')
            ->assertJsonPath('message', 'Acesso negado.');
    })->with(['paciente' => ['client'], 'sem papel' => [null]]);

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

        $this->putJson('/api/v1/clinic/settings', ['timezone' => 'America/Manaus', 'opening_time' => '09:00', 'closing_time' => '19:00'])
            ->assertOk();

        Carbon::setTestNow('2026-10-08 14:08:12');

        $this->putJson('/api/v1/clinic/settings', ['timezone' => 'America/Sao_Paulo', 'opening_time' => '08:00', 'closing_time' => '18:00'])
            ->assertOk();

        expect($this->clinic->fresh()->clinic_settings_confirmed_at?->toDateTimeString())->toBe('2026-10-08 14:03:12')
            ->and($other->fresh()->clinic_settings_confirmed_at)->toBeNull();
    });
});
