<?php

declare(strict_types=1);

use App\Enums\OnboardingStep;
use App\Models\Clinic;
use App\Models\User;
use App\Services\Clinic\ClinicProvisioningService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

const ME_URL = '/api/v1/me';

function meMember(string $clinicId, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    $user = User::factory()->create(['clinic_id' => $clinicId]);
    $user->assignRole($role);

    return $user;
}

it('informa no perfil que a clínica não trabalha com comissão, ignorando a configuração de outra clínica', function (): void {
    $clinic = Clinic::factory()->create(['uses_commission' => false]);
    Clinic::factory()->create(['uses_commission' => true]);

    Passport::actingAs(meMember($clinic->id, 'owner'));

    $this->getJson(ME_URL)
        ->assertOk()
        ->assertJsonPath('data.clinic.id', $clinic->id)
        ->assertJsonPath('data.clinic.uses_commission', false);
});

it('o profissional lê a configuração da clínica e o perfil concorda com ela no uso de comissão', function (): void {
    $clinic = Clinic::factory()->create(['uses_commission' => false]);

    Passport::actingAs(meMember($clinic->id, 'professional'));

    $this->getJson('/api/v1/clinic/settings')
        ->assertOk()
        ->assertJsonPath('data.id', $clinic->id)
        ->assertJsonPath('data.uses_commission', false);

    $this->getJson(ME_URL)
        ->assertOk()
        ->assertJsonPath('data.clinic.uses_commission', false);
});

// ─── Estado do onboarding no perfil ──────────────────────────────────────────

it('considera concluído o onboarding da clínica que já operava e não tem data de conclusão', function (): void {
    $clinic = Clinic::factory()->create([
        'onboarding_step' => OnboardingStep::Completed,
        'onboarding_completed_at' => null,
    ]);

    Passport::actingAs(meMember($clinic->id, 'admin'));

    $this->getJson(ME_URL)
        ->assertOk()
        ->assertJsonPath('data.clinic.onboarding_completed', true);
});

it('não considera concluído o onboarding parado num passo, mesmo com data de conclusão gravada', function (): void {
    $clinic = Clinic::factory()->create([
        'onboarding_step' => OnboardingStep::ClinicSetup,
        'onboarding_completed_at' => now(),
    ]);

    Passport::actingAs(meMember($clinic->id, 'owner'));

    $this->getJson(ME_URL)
        ->assertOk()
        ->assertJsonPath('data.clinic.onboarding_completed', false);
});

it('mantém no perfil os dados da clínica ao lado do estado do onboarding', function (): void {
    $clinic = Clinic::factory()->create([
        'name' => 'Clínica Aurora',
        'document' => '11222333000181',
        'timezone' => 'America/Belem',
        'uses_commission' => true,
        'onboarding_step' => OnboardingStep::SettingPassword,
    ]);

    Passport::actingAs(meMember($clinic->id, 'owner'));

    $this->getJson(ME_URL)
        ->assertOk()
        ->assertJsonPath('data.clinic', [
            'id' => $clinic->id,
            'name' => 'Clínica Aurora',
            'document' => '11222333000181',
            'timezone' => 'America/Belem',
            'uses_commission' => true,
            'onboarding_step' => 'setting_password',
            'onboarding_completed' => false,
            'access' => ['status' => 'active', 'trial_ends_at' => null, 'deletion_at' => null],
        ]);
});

it('reporta o onboarding da própria clínica, ignorando o passo de outra clínica', function (): void {
    $clinic = Clinic::factory()->create(['onboarding_step' => OnboardingStep::Completed]);
    Clinic::factory()->create(['onboarding_step' => OnboardingStep::Registered]);

    Passport::actingAs(meMember($clinic->id, 'receptionist'));

    $this->getJson(ME_URL)
        ->assertOk()
        ->assertJsonPath('data.clinic.id', $clinic->id)
        ->assertJsonPath('data.clinic.onboarding_step', 'completed')
        ->assertJsonPath('data.clinic.onboarding_completed', true);
});

// ─── CNPJ da clínica no perfil ───────────────────────────────────────────────

it('preserva no perfil as letras do CNPJ alfanumérico informado com máscara', function (): void {
    Notification::fake();

    $provisioned = app(ClinicProvisioningService::class)
        ->provision('Clínica Alfanumérica', '12.ABC.345/01DE-35', 'Ana Dona', 'ana@clinica.com');

    Passport::actingAs($provisioned->owner);

    $this->getJson(ME_URL)
        ->assertOk()
        ->assertJsonPath('data.clinic.document', '12ABC34501DE35');
});

it('entrega o CNPJ como nulo no perfil da clínica que não tem documento gravado', function (): void {
    $clinic = Clinic::factory()->create(['document' => null]);

    Passport::actingAs(meMember($clinic->id, 'admin'));

    $payload = $this->getJson(ME_URL)->assertOk()->json('data.clinic');

    expect($payload)->toHaveKey('document')
        ->and($payload['document'])->toBeNull();
});

// ─── Fuso horário da clínica no perfil ───────────────────────────────────────

it('entrega o fuso da clínica ao cliente do portal', function (): void {
    $clinic = Clinic::factory()->create(['timezone' => 'America/Fortaleza']);

    Passport::actingAs(meMember($clinic->id, 'client'));

    $this->getJson(ME_URL)
        ->assertOk()
        ->assertJsonPath('data.roles', ['client'])
        ->assertJsonPath('data.clinic.timezone', 'America/Fortaleza');
});

// ─── Consumidores que não carregam a relação seguem sem o bloco clinic ───────

it('não inclui o bloco da clínica na listagem de usuários nem consulta clinics por linha', function (): void {
    $clinic = Clinic::factory()->create(['onboarding_step' => OnboardingStep::Completed]);
    $admin = meMember($clinic->id, 'admin');
    meMember($clinic->id, 'professional');
    meMember($clinic->id, 'receptionist');

    Passport::actingAs($admin);

    $clinicQueries = 0;
    DB::listen(function (QueryExecuted $query) use (&$clinicQueries): void {
        if (str_contains($query->sql, 'from "clinics"')) {
            $clinicQueries++;
        }
    });

    $response = $this->getJson('/api/v1/users')->assertOk();

    expect($response->json('data'))->toHaveCount(3);

    foreach ($response->json('data') as $user) {
        expect($user)->not->toHaveKey('clinic')
            ->and($user['clinic_id'])->toBe($clinic->id);
    }

    // A única leitura de `clinics` permitida é a da guarda de cadastro concluído,
    // uma por requisição. Com três usuários na listagem, qualquer consulta por
    // linha levaria o contador a quatro.
    expect($clinicQueries)->toBe(1);
});

it('não inclui o bloco da clínica no registro do portal', function (): void {
    $clinic = Clinic::factory()->create(['onboarding_step' => OnboardingStep::Completed]);

    PassportProxyClient::configure();

    $response = $this->postJson('/api/v1/portal/register', [
        'name' => 'Joana Paciente',
        'email' => 'joana@email.com',
        'password' => 'Senha@2026',
        'password_confirmation' => 'Senha@2026',
        'cpf' => '987.654.321-00',
        'phone' => '(48) 99999-0009',
        'clinic_id' => $clinic->id,
    ])->assertCreated();

    expect($response->json('data.user'))->not->toHaveKey('clinic');
});
