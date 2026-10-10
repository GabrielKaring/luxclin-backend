<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\ClinicAccessStatus;
use App\Enums\CommissionType;
use App\Enums\DataSubjectRequestType;
use App\Enums\OnboardingStep;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\ClinicalRecord;
use App\Models\Commission;
use App\Models\DataSubjectRequest;
use App\Models\Procedure;
use App\Models\User;
use App\Services\Pdf\Contracts\PdfRendererInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\FakePdfRenderer;

uses(RefreshDatabase::class);

const WRITE_FROZEN_NOW = '2026-01-20 10:00:00';
const WRITE_EXPIRED_ENDS_AT = '2026-01-06 10:00:00';
const WRITE_EXPIRED_DELETION_AT = '2026-04-06 10:00:00';
const WRITE_TRIAL_MESSAGE = 'O período de teste terminou. Seus dados seguem disponíveis para consulta e exportação.';

beforeEach(function (): void {
    $this->travelTo(Carbon::parse(WRITE_FROZEN_NOW, 'UTC'));
});

function trialWriteClinic(ClinicAccessStatus $status, ?string $trialEndsAt, array $attributes = []): Clinic
{
    return Clinic::factory()->create([
        'access_status' => $status,
        'trial_ends_at' => $trialEndsAt === null ? null : Carbon::parse($trialEndsAt, 'UTC'),
        ...$attributes,
    ]);
}

function trialExpiredClinic(): Clinic
{
    return trialWriteClinic(ClinicAccessStatus::TrialExpired, WRITE_EXPIRED_ENDS_AT);
}

function trialWriteMember(Clinic $clinic, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

function trialWriteCommissionedSale(Clinic $clinic, User $patient, User $professional): void
{
    $startsAt = Carbon::parse('2026-01-12 15:00:00', 'UTC');
    $procedure = Procedure::factory()->create(['clinic_id' => $clinic->id]);

    $appointment = Appointment::factory()->create([
        'clinic_id' => $clinic->id,
        'client_id' => $patient->id,
        'professional_id' => $professional->id,
        'procedure_id' => $procedure->id,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->copy()->addHour(),
        'status' => AppointmentStatus::Completed,
        'price' => 150,
    ]);

    Commission::factory()->create([
        'clinic_id' => $clinic->id,
        'appointment_id' => $appointment->id,
        'professional_id' => $professional->id,
        'procedure_id' => $procedure->id,
        'commission_type' => CommissionType::Percentage,
        'commission_value' => 10,
        'price' => 150,
        'amount' => 15,
        'period' => '2026-01',
    ]);
}

function trialWriteRoom(): TestResponse
{
    return test()->postJson('/api/v1/rooms', ['name' => 'Sala Nova', 'capacity' => 2]);
}

function expectTrialExpired(TestResponse $response, string $deletionAt): void
{
    $response->assertForbidden();
    $body = $response->json();

    expect(array_keys($body))->toEqualCanonicalizing(['error', 'code', 'message', 'deletion_at'])
        ->and($body['error'])->toBeTrue()
        ->and($body['code'])->toBe('TRIAL_EXPIRED')
        ->and($body['message'])->toBe(WRITE_TRIAL_MESSAGE)
        ->and($body['deletion_at'])->toEndWith('Z')
        ->and(Carbon::parse($body['deletion_at'])->equalTo(Carbon::parse($deletionAt, 'UTC')))->toBeTrue();
}

function expectNotTrialBlocked(TestResponse $response): void
{
    expect($response->status())->not->toBe(403);
}

function trialPortalRegister(Clinic $clinic): TestResponse
{
    return test()->postJson('/api/v1/portal/register', [
        'name' => 'Joana Paciente',
        'email' => 'joana@email.com',
        'cpf' => '987.654.321-00',
        'phone' => '(48) 99999-0009',
        'clinic_id' => $clinic->id,
    ]);
}

describe('teste vencido', function (): void {
    it('recusa a escrita com TRIAL_EXPIRED e a data de eliminação em cada grupo de rotas', function (string $role, string $method, string $uri): void {
        $clinic = trialExpiredClinic();
        $actor = trialWriteMember($clinic, $role);

        if (str_contains($uri, '{record}')) {
            $uri = str_replace('{record}', ClinicalRecord::factory()->create(['clinic_id' => $clinic->id])->id, $uri);
        }

        Passport::actingAs($actor);

        expectTrialExpired($this->json($method, $uri, []), WRITE_EXPIRED_DELETION_AT);
    })->with([
        'usuários' => ['owner', 'POST', '/api/v1/users'],
        'profissionais' => ['owner', 'POST', '/api/v1/professionals'],
        'fechamento de comissões' => ['owner', 'POST', '/api/v1/commissions/close'],
        'salas' => ['owner', 'POST', '/api/v1/rooms'],
        'configurações da clínica' => ['owner', 'PUT', '/api/v1/clinic/settings'],
        'prontuário' => ['owner', 'PUT', '/api/v1/records/{record}'],
        'agendamentos' => ['owner', 'POST', '/api/v1/appointments'],
        'clientes' => ['owner', 'POST', '/api/v1/clients'],
        'matriz de permissões' => ['owner', 'PUT', '/api/v1/settings/permissions/admin'],
        'perfil no portal' => ['client', 'PATCH', '/api/v1/portal/profile'],
        'agendamento no portal' => ['client', 'POST', '/api/v1/portal/appointments'],
    ]);

    it('recusa a escrita quando a data de fim chegou mesmo sem o vencimento gravado', function (): void {
        Passport::actingAs(trialWriteMember(trialWriteClinic(ClinicAccessStatus::Trial, WRITE_FROZEN_NOW), 'owner'));

        expectTrialExpired(trialWriteRoom(), '2026-04-20 10:00:00');

        $this->assertDatabaseMissing('rooms', ['name' => 'Sala Nova']);
    });

    it('informa a eliminação sete dias depois do aviso atrasado no /me e no bloqueio de escrita', function (): void {
        $clinic = trialWriteClinic(ClinicAccessStatus::TrialExpired, '2025-09-01 10:00:00', [
            'trial_deletion_warned_at' => Carbon::parse('2026-01-18 13:30:00', 'UTC'),
        ]);
        Passport::actingAs(trialWriteMember($clinic, 'owner'));

        $deletionAt = $this->getJson('/api/v1/me')->assertOk()->json('data.clinic.access.deletion_at');

        expect(Carbon::parse($deletionAt)->equalTo(Carbon::parse('2026-01-25 13:30:00', 'UTC')))->toBeTrue();
        expectTrialExpired(trialWriteRoom(), '2026-01-25 13:30:00');
    });

    it('entrega a consulta e as exportações com o conteúdo do período', function (string $uri, string $contentType, string $expected): void {
        $this->app->instance(PdfRendererInterface::class, new FakePdfRenderer);
        $clinic = trialExpiredClinic();
        $patient = trialWriteMember($clinic, 'client');
        $professional = trialWriteMember($clinic, 'professional');
        trialWriteCommissionedSale($clinic, $patient, $professional);
        $placeholders = ['{client}' => $patient->id, '{professional}' => $professional->id];

        Passport::actingAs(trialWriteMember($clinic, 'owner'));

        $response = $this->get(strtr($uri, $placeholders))->assertOk();

        expect($response->headers->get('Content-Type'))->toStartWith($contentType)
            ->and((string) $response->getContent())->toContain(strtr($expected, $placeholders));
    })->with([
        'lista de clientes' => ['/api/v1/clients', 'application/json', '{client}'],
        'exportação financeira' => ['/api/v1/financial/export?period=2026-01', 'text/csv', 'Faturamento bruto;150,00'],
        'prontuário em PDF' => ['/api/v1/clients/{client}/medical-record.pdf', 'application/pdf', FakePdfRenderer::CONTENTS],
        'extrato de comissões' => ['/api/v1/commissions/export?period=2026-01&professional_id={professional}', 'application/pdf', FakePdfRenderer::CONTENTS],
    ]);

    it('deixa o owner com o cadastro incompleto gravar todos os passos do cadastro', function (): void {
        $clinic = trialWriteClinic(ClinicAccessStatus::TrialExpired, WRITE_EXPIRED_ENDS_AT, [
            'document' => null,
            'onboarding_step' => OnboardingStep::SettingPassword,
            'onboarding_completed_at' => null,
        ]);

        Passport::actingAs(trialWriteMember($clinic, 'owner'));

        $this->postJson('/api/v1/onboarding/password', [
            'password' => 'S3nhaF0rte#2026',
            'password_confirmation' => 'S3nhaF0rte#2026',
        ])->assertOk()->assertJsonPath('data.step', OnboardingStep::ProfileSetup->value);
        $this->postJson('/api/v1/onboarding/profile', [
            'name' => 'Ana Carolina Dona',
            'cpf' => '529.982.247-25',
            'phone' => '(11) 98888-7777',
        ])->assertOk()->assertJsonPath('data.step', OnboardingStep::ClinicSetup->value);
        $this->postJson('/api/v1/onboarding/clinic', [
            'legal_name' => 'Bem Estar Serviços Médicos LTDA',
            'document' => '11.222.333/0001-81',
            'phone' => '(11) 3344-5566',
            'zip_code' => '01310-100',
            'street' => 'Avenida Paulista',
            'number' => '1000',
            'district' => 'Bela Vista',
            'city' => 'São Paulo',
            'state' => 'SP',
        ])->assertOk()->assertJsonPath('data.step', OnboardingStep::Preferences->value);
        $this->postJson('/api/v1/onboarding/preferences', [
            'timezone' => 'America/Sao_Paulo',
            'opening_time' => '08:00',
            'closing_time' => '18:00',
            'uses_commission' => false,
        ])->assertOk()->assertJsonPath('data.completed', true);

        expect($clinic->fresh()->document)->toBe('11222333000181')
            ->and($clinic->fresh()->onboarding_completed_at)->not->toBeNull();
    });

    it('mantém sessão, troca de e-mail e direitos do titular fora do bloqueio', function (string $role, string $uri, ?DataSubjectRequestType $dsr): void {
        $clinic = trialExpiredClinic();
        $actor = trialWriteMember($clinic, $role);

        if ($dsr !== null) {
            $request = DataSubjectRequest::factory()->create([
                'clinic_id' => $clinic->id,
                'client_id' => trialWriteMember($clinic, 'client')->id,
                'type' => $dsr,
            ]);
            $uri = str_replace('{dsr}', $request->id, $uri);
        }

        Passport::actingAs($actor);

        expectNotTrialBlocked($this->postJson($uri, []));
    })->with([
        'logout' => ['owner', '/api/v1/auth/logout', null],
        'troca de senha' => ['owner', '/api/v1/auth/change-password', null],
        'troca de e-mail' => ['owner', '/api/v1/me/email-change', null],
        'solicitação do titular' => ['client', '/api/v1/privacy/requests', null],
        'execução da exportação do titular' => ['owner', '/api/v1/privacy/requests/{dsr}/export', DataSubjectRequestType::Export],
        'execução da anonimização do titular' => ['owner', '/api/v1/privacy/requests/{dsr}/anonymize', DataSubjectRequestType::Deletion],
    ]);

    it('responde cadastro pendente antes de teste vencido', function (): void {
        $clinic = trialWriteClinic(ClinicAccessStatus::TrialExpired, WRITE_EXPIRED_ENDS_AT, [
            'onboarding_step' => OnboardingStep::ProfileSetup,
            'onboarding_completed_at' => null,
        ]);

        Passport::actingAs(trialWriteMember($clinic, 'owner'));

        trialWriteRoom()->assertForbidden()->assertJsonPath('code', 'ONBOARDING_INCOMPLETE');
    });
});

it('deixa escrever a clínica em teste vigente ou ativa, mesmo com outra clínica vencida', function (ClinicAccessStatus $status, ?string $trialEndsAt): void {
    trialWriteMember(trialExpiredClinic(), 'owner');

    Passport::actingAs(trialWriteMember(trialWriteClinic($status, $trialEndsAt), 'owner'));

    trialWriteRoom()->assertCreated();
})->with([
    'teste a um minuto do fim' => [ClinicAccessStatus::Trial, '2026-01-20 10:01:00'],
    'ativa com data de teste antiga' => [ClinicAccessStatus::Active, WRITE_EXPIRED_ENDS_AT],
]);

it('deixa a escrita de usuário sem clínica para a autorização da rota', function (): void {
    trialWriteMember(trialExpiredClinic(), 'owner');

    Passport::actingAs(User::factory()->create(['clinic_id' => null]));

    trialWriteRoom()->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
});

describe('cadastro pelo portal', function (): void {
    it('recusa o cadastro na clínica com o teste vencido', function (ClinicAccessStatus $status, string $trialEndsAt): void {
        trialPortalRegister(trialWriteClinic($status, $trialEndsAt))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonPath('details.clinic_id', ['Esta clínica não está aceitando novos cadastros pelo portal.']);

        $this->assertDatabaseMissing('portal_registration_intents', ['email' => 'joana@email.com']);
    })->with([
        'vencimento gravado' => [ClinicAccessStatus::TrialExpired, WRITE_EXPIRED_ENDS_AT],
        'data de fim chegou sem vencimento gravado' => [ClinicAccessStatus::Trial, WRITE_FROZEN_NOW],
    ]);

    it('aceita o cadastro na clínica em teste vigente', function (): void {
        $clinic = trialWriteClinic(ClinicAccessStatus::Trial, '2026-01-27 10:00:00');

        trialPortalRegister($clinic)->assertStatus(202);

        $this->assertDatabaseHas('portal_registration_intents', ['email' => 'joana@email.com', 'clinic_id' => $clinic->id]);
    });
});
