<?php

declare(strict_types=1);

use App\Enums\ClinicAccessStatus;
use App\Enums\DataSubjectRequestType;
use App\Enums\OnboardingStep;
use App\Models\Clinic;
use App\Models\ClinicalRecord;
use App\Models\DataSubjectRequest;
use App\Models\User;
use App\Services\Pdf\Contracts\PdfRendererInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\FakePdfRenderer;
use Tests\Support\PassportProxyClient;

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
    PassportProxyClient::configure();

    return test()->postJson('/api/v1/portal/register', [
        'name' => 'Joana Paciente',
        'email' => 'joana@email.com',
        'password' => 'Senha@2026',
        'password_confirmation' => 'Senha@2026',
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

    it('mantém a consulta e as exportações abertas', function (string $role, string $uri): void {
        $this->app->instance(PdfRendererInterface::class, new FakePdfRenderer);
        $clinic = trialExpiredClinic();
        $patient = trialWriteMember($clinic, 'client');

        Passport::actingAs(trialWriteMember($clinic, $role));

        expectNotTrialBlocked($this->get(str_replace('{client}', $patient->id, $uri)));
    })->with([
        'lista de clientes' => ['owner', '/api/v1/clients'],
        'exportação financeira' => ['owner', '/api/v1/financial/export?period=2026-01'],
        'prontuário em PDF' => ['owner', '/api/v1/clients/{client}/medical-record.pdf'],
        'extrato de comissões' => ['professional', '/api/v1/commissions/export?period=2026-01'],
    ]);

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

        $this->assertDatabaseMissing('users', ['email' => 'joana@email.com']);
    })->with([
        'vencimento gravado' => [ClinicAccessStatus::TrialExpired, WRITE_EXPIRED_ENDS_AT],
        'data de fim chegou sem vencimento gravado' => [ClinicAccessStatus::Trial, WRITE_FROZEN_NOW],
    ]);

    it('aceita o cadastro na clínica em teste vigente', function (): void {
        $clinic = trialWriteClinic(ClinicAccessStatus::Trial, '2026-01-27 10:00:00');

        trialPortalRegister($clinic)->assertCreated();

        $this->assertDatabaseHas('users', ['email' => 'joana@email.com', 'clinic_id' => $clinic->id]);
    });
});
