<?php

declare(strict_types=1);

use App\Enums\OnboardingStep;
use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

const GUARD_APPOINTMENTS_URL = '/api/v1/appointments?date=2026-08-18';

const GUARD_SUMMARY_URL = '/api/v1/financial/summary';

/** Passos em que o cadastro ainda não terminou. */
function guardPendingSteps(): array
{
    return [
        'registered' => [OnboardingStep::Registered],
        'senha' => [OnboardingStep::SettingPassword],
        'perfil' => [OnboardingStep::ProfileSetup],
        'dados da clínica' => [OnboardingStep::ClinicSetup],
        'preferências' => [OnboardingStep::Preferences],
    ];
}

function guardClinicAt(OnboardingStep $step): Clinic
{
    return Clinic::factory()->create([
        'onboarding_step' => $step,
        'onboarding_completed_at' => $step->isCompleted() ? now() : null,
    ]);
}

function guardUserOf(Clinic $clinic, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-08-18 12:00:00');
});

// ─── Rotas de negócio ficam fechadas enquanto o cadastro não termina ─────────

it('recusa a agenda da clínica que não concluiu o cadastro', function (OnboardingStep $step): void {
    Passport::actingAs(guardUserOf(guardClinicAt($step), 'admin'));

    $this->getJson(GUARD_APPOINTMENTS_URL)
        ->assertForbidden()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'ONBOARDING_INCOMPLETE')
        ->assertJsonPath('message', 'Conclua o cadastro da clínica para usar o sistema.')
        ->assertJsonPath('onboarding_step', $step->value);
})->with(guardPendingSteps());

it('recusa o resumo financeiro da clínica que não concluiu o cadastro', function (OnboardingStep $step): void {
    Passport::actingAs(guardUserOf(guardClinicAt($step), 'owner'));

    $this->getJson(GUARD_SUMMARY_URL)
        ->assertForbidden()
        ->assertJsonPath('code', 'ONBOARDING_INCOMPLETE')
        ->assertJsonPath('onboarding_step', $step->value);
})->with(guardPendingSteps());

it('recusa a criação de usuário na clínica que não concluiu o cadastro', function (): void {
    Passport::actingAs(guardUserOf(guardClinicAt(OnboardingStep::ProfileSetup), 'admin'));

    $this->postJson('/api/v1/users', [
        'name' => 'Novo Recepcionista',
        'email' => 'recepcao@clinica.com',
        'role' => 'receptionist',
    ])
        ->assertForbidden()
        ->assertJsonPath('code', 'ONBOARDING_INCOMPLETE');

    $this->assertDatabaseMissing('users', ['email' => 'recepcao@clinica.com']);
});

// ─── O que precisa continuar aberto para o owner terminar o cadastro ─────────

it('entrega o perfil autenticado com o passo pendente do cadastro', function (): void {
    $clinic = guardClinicAt(OnboardingStep::ClinicSetup);

    Passport::actingAs(guardUserOf($clinic, 'owner'));

    $this->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.clinic.id', $clinic->id)
        ->assertJsonPath('data.clinic.onboarding_step', OnboardingStep::ClinicSetup->value)
        ->assertJsonPath('data.clinic.onboarding_completed', false);
});

it('deixa o owner submeter um passo do cadastro ainda pendente', function (): void {
    Passport::actingAs(guardUserOf(guardClinicAt(OnboardingStep::ClinicSetup), 'owner'));

    $this->postJson('/api/v1/onboarding/clinic', [
        'legal_name' => 'Bem Estar Serviços Médicos LTDA',
        'phone' => '(11) 3344-5566',
        'zip_code' => '01310-100',
        'street' => 'Avenida Paulista',
        'number' => '1000',
        'district' => 'Bela Vista',
        'city' => 'São Paulo',
        'state' => 'SP',
    ])
        ->assertOk()
        ->assertJsonPath('data.step', OnboardingStep::Preferences->value);
});

it('deixa o owner concluir o último passo e abrir a clínica', function (): void {
    Passport::actingAs(guardUserOf(guardClinicAt(OnboardingStep::Preferences), 'owner'));

    $this->postJson('/api/v1/onboarding/preferences', [
        'timezone' => 'America/Bahia',
        'opening_time' => '09:30',
        'closing_time' => '19:00',
        'uses_commission' => true,
    ])
        ->assertOk()
        ->assertJsonPath('data.completed', true);
});

// ─── Cadastro concluído devolve o acesso ao resto da API ─────────────────────

it('entrega a agenda depois de concluído o cadastro da clínica', function (): void {
    Passport::actingAs(guardUserOf(guardClinicAt(OnboardingStep::Completed), 'admin'));

    $this->getJson(GUARD_APPOINTMENTS_URL)->assertOk();
});

it('entrega o resumo financeiro depois de concluído o cadastro da clínica', function (): void {
    Passport::actingAs(guardUserOf(guardClinicAt(OnboardingStep::Completed), 'owner'));

    $this->getJson(GUARD_SUMMARY_URL)->assertOk();
});

it('libera a agenda ao owner assim que o último passo é submetido, sem novo login', function (): void {
    $owner = guardUserOf(guardClinicAt(OnboardingStep::Preferences), 'owner');

    Passport::actingAs($owner);

    $this->getJson(GUARD_APPOINTMENTS_URL)->assertForbidden();

    $this->postJson('/api/v1/onboarding/preferences', [
        'timezone' => 'America/Sao_Paulo',
        'opening_time' => '08:00',
        'closing_time' => '18:00',
        'uses_commission' => false,
    ])->assertOk();

    $this->getJson(GUARD_APPOINTMENTS_URL)->assertOk();
});

// ─── Usuário sem clínica não é caso desta guarda ─────────────────────────────

it('deixa o usuário sem clínica atravessar a guarda e ser recusado pela autorização da rota', function (): void {
    // Sem clínica não há cadastro a concluir: quem responde por essa conta é a
    // autorização da rota, não a guarda de onboarding.
    Passport::actingAs(User::factory()->create(['clinic_id' => null]));

    $this->getJson('/api/v1/users')
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN')
        ->assertJsonMissingPath('onboarding_step');
});

// ─── Ordem: o cadastro pendente responde antes da checagem de papel ──────────

it('recusa por cadastro pendente, e não por papel, quem não teria acesso à rota', function (): void {
    Passport::actingAs(guardUserOf(guardClinicAt(OnboardingStep::SettingPassword), 'client'));

    $this->getJson('/api/v1/users')
        ->assertForbidden()
        ->assertJsonPath('code', 'ONBOARDING_INCOMPLETE');
});

it('recusa por papel o mesmo usuário quando o cadastro da clínica está concluído', function (): void {
    Passport::actingAs(guardUserOf(guardClinicAt(OnboardingStep::Completed), 'client'));

    $this->getJson('/api/v1/users')
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN');
});

it('recusa por cadastro pendente, e não por permissão, quem não teria acesso ao financeiro', function (): void {
    Passport::actingAs(guardUserOf(guardClinicAt(OnboardingStep::Preferences), 'professional'));

    $this->getJson(GUARD_SUMMARY_URL)
        ->assertForbidden()
        ->assertJsonPath('code', 'ONBOARDING_INCOMPLETE');
});

// ─── Portal do cliente ───────────────────────────────────────────────────────

it('recusa ao cliente a agenda do portal de clínica que não concluiu o cadastro', function (): void {
    $clinic = guardClinicAt(OnboardingStep::ClinicSetup);

    Passport::actingAs(guardUserOf($clinic, 'client'));

    $this->getJson('/api/v1/portal/appointments')
        ->assertForbidden()
        ->assertJsonPath('code', 'ONBOARDING_INCOMPLETE')
        ->assertJsonPath('onboarding_step', OnboardingStep::ClinicSetup->value);
});

it('entrega ao cliente a agenda do portal de clínica com cadastro concluído', function (): void {
    Passport::actingAs(guardUserOf(guardClinicAt(OnboardingStep::Completed), 'client'));

    $this->getJson('/api/v1/portal/appointments')->assertOk();
});

it('recusa o registro no portal de clínica que não concluiu o cadastro', function (OnboardingStep $step): void {
    PassportProxyClient::configure();

    $clinic = guardClinicAt($step);

    $this->postJson('/api/v1/portal/register', [
        'name' => 'Joana Paciente',
        'email' => 'joana@email.com',
        'password' => 'senha@2026',
        'password_confirmation' => 'senha@2026',
        'cpf' => '987.654.321-00',
        'phone' => '(48) 99999-0009',
        'clinic_id' => $clinic->id,
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('details.clinic_id.0', 'Esta clínica ainda não está atendendo pelo portal.');

    $this->assertDatabaseMissing('users', ['email' => 'joana@email.com']);
})->with(guardPendingSteps());

it('aceita o registro no portal de clínica com cadastro concluído', function (): void {
    PassportProxyClient::configure();

    $clinic = guardClinicAt(OnboardingStep::Completed);

    $this->postJson('/api/v1/portal/register', [
        'name' => 'Joana Paciente',
        'email' => 'joana@email.com',
        'password' => 'senha@2026',
        'password_confirmation' => 'senha@2026',
        'cpf' => '987.654.321-00',
        'phone' => '(48) 99999-0009',
        'clinic_id' => $clinic->id,
    ])->assertCreated();

    $this->assertDatabaseHas('users', ['email' => 'joana@email.com', 'clinic_id' => $clinic->id]);
});

// ─── A guarda não substitui a autenticação nem prende quem quer sair ─────────

it('cobra autenticação na rota de negócio antes de falar em cadastro pendente', function (): void {
    guardClinicAt(OnboardingStep::ClinicSetup);

    $this->getJson(GUARD_APPOINTMENTS_URL)
        ->assertUnauthorized()
        ->assertJsonPath('code', 'UNAUTHENTICATED')
        ->assertJsonMissingPath('onboarding_step');
});

it('mantém o logout aberto a quem ainda não concluiu o cadastro', function (): void {
    Passport::actingAs(guardUserOf(guardClinicAt(OnboardingStep::ProfileSetup), 'owner'));

    $this->postJson('/api/v1/auth/logout')->assertOk();
});

// ─── A guarda olha a clínica do usuário, e só ela ────────────────────────────

it('não bloqueia a clínica com cadastro concluído por causa do cadastro pendente de outra', function (): void {
    guardClinicAt(OnboardingStep::Registered);

    Passport::actingAs(guardUserOf(guardClinicAt(OnboardingStep::Completed), 'admin'));

    $this->getJson(GUARD_APPOINTMENTS_URL)->assertOk();
});

it('deixa passar o usuário cuja clínica não é mais encontrada', function (): void {
    $clinic = guardClinicAt(OnboardingStep::ClinicSetup);
    $admin = guardUserOf($clinic, 'admin');
    $clinic->delete();

    Passport::actingAs($admin);

    $this->getJson('/api/v1/users')->assertOk();
});

// ─── Escrita de outro módulo também não passa ────────────────────────────────

it('recusa a gravação das configurações da clínica que não concluiu o cadastro', function (): void {
    $clinic = Clinic::factory()->create([
        'onboarding_step' => OnboardingStep::Preferences,
        'onboarding_completed_at' => null,
        'timezone' => 'America/Sao_Paulo',
    ]);

    Passport::actingAs(guardUserOf($clinic, 'owner'));

    $this->putJson('/api/v1/clinic/settings', [
        'timezone' => 'America/Bahia',
        'opening_time' => '07:00',
        'closing_time' => '21:00',
    ])
        ->assertForbidden()
        ->assertJsonPath('code', 'ONBOARDING_INCOMPLETE')
        ->assertJsonPath('onboarding_step', OnboardingStep::Preferences->value);

    $this->assertDatabaseHas('clinics', ['id' => $clinic->id, 'timezone' => 'America/Sao_Paulo']);
});

// ─── Forma do corpo da recusa ────────────────────────────────────────────────

it('devolve o passo pendente como string no corpo da recusa, e não como objeto', function (): void {
    Passport::actingAs(guardUserOf(guardClinicAt(OnboardingStep::Registered), 'admin'));

    $body = $this->getJson(GUARD_APPOINTMENTS_URL)->assertForbidden()->json();

    expect($body['onboarding_step'])->toBeString()
        ->and($body['error'])->toBeTrue();
});
