<?php

declare(strict_types=1);

use App\Enums\InvitationContext;
use App\Enums\OnboardingStep;
use App\Models\Clinic;
use App\Models\User;
use App\Repositories\Contracts\InvitationTokenRepositoryInterface;
use App\Services\Clinic\ClinicProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

const SESSION_URL = '/api/v1/onboarding/session';

const SESSION_CONTRACT = ['access_token', 'refresh_token', 'token_type', 'expires_in', 'refresh_token_expires_in', 'step'];

/**
 * Owner recém-provisionado: ainda sem senha definida e sem e-mail confirmado.
 */
function sessionOwnerOf(Clinic $clinic, array $attributes = []): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $owner = User::factory()->unverified()->create(array_merge([
        'clinic_id' => $clinic->id,
    ], $attributes));

    $owner->assignRole('owner');

    return $owner;
}

/**
 * Grava um convite de onboarding válido e devolve o token em claro.
 */
function sessionInviteFor(User $owner): string
{
    $token = Str::random(64);

    app(InvitationTokenRepositoryInterface::class)->store(
        $owner->id,
        InvitationContext::CLINIC_ONBOARDING,
        $token,
        now()->addMinutes(InvitationContext::CLINIC_ONBOARDING->expiresInMinutes()),
    );

    return $token;
}

function sessionInviteRow(string $userId): ?object
{
    return DB::table('invitation_tokens')->where('user_id', $userId)->first();
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-08-18 09:00:00');
    Notification::fake();

    PassportProxyClient::configure();

    $this->clinic = Clinic::factory()->create([
        'onboarding_step' => OnboardingStep::Registered,
        'onboarding_completed_at' => null,
    ]);

    $this->owner = sessionOwnerOf($this->clinic);
    $this->token = sessionInviteFor($this->owner);
});

// ─── Troca do convite por uma sessão ─────────────────────────────────────────

it('devolve o contrato completo de sessão, com o tipo e a validade de um login comum', function (): void {
    $data = $this->postJson(SESSION_URL, ['token' => $this->token])
        ->assertOk()
        ->assertJsonStructure(['data' => SESSION_CONTRACT])
        ->json('data');

    expect($data['token_type'])->toBe('Bearer')
        ->and($data['refresh_token_expires_in'])->toBe(604800)
        ->and($data['expires_in'])->toBeGreaterThan(3500)
        ->and($data['expires_in'])->toBeLessThanOrEqual(3600);
});

it('emite uma sessão que autentica o owner do convite, ainda pendente de ativação', function (): void {
    $session = $this->postJson(SESSION_URL, ['token' => $this->token])->assertOk()->json('data');

    $this->withToken($session['access_token'])
        ->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.id', $this->owner->id)
        ->assertJsonPath('data.clinic_id', $this->clinic->id)
        ->assertJsonPath('data.roles', ['owner'])
        ->assertJsonPath('data.pending_activation', true)
        ->assertJsonPath('data.email_verified_at', null);
});

it('emite um refresh token que renova a sessão do owner', function (): void {
    $session = $this->postJson(SESSION_URL, ['token' => $this->token])->assertOk()->json('data');

    $renewed = $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $session['refresh_token']])
        ->assertOk()
        ->json('data');

    $this->withToken($renewed['access_token'])
        ->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.id', $this->owner->id);
});

it('abre a sessão do dono do convite apresentado, sem tocar em outra clínica', function (): void {
    $outraClinica = Clinic::factory()->create([
        'onboarding_step' => OnboardingStep::Registered,
        'onboarding_completed_at' => null,
    ]);
    $outroOwner = sessionOwnerOf($outraClinica);
    $outroToken = sessionInviteFor($outroOwner);

    $session = $this->postJson(SESSION_URL, ['token' => $outroToken])->assertOk()->json('data');

    $this->withToken($session['access_token'])
        ->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.id', $outroOwner->id)
        ->assertJsonPath('data.clinic_id', $outraClinica->id);

    expect($this->clinic->fresh()->onboarding_step)->toBe(OnboardingStep::Registered)
        ->and(sessionInviteRow($this->owner->id)->used_at)->toBeNull();
});

// ─── Passo devolvido e retomada do cadastro ──────────────────────────────────

it('avança e persiste o cadastro de recém-registrado na definição de senha', function (): void {
    $this->postJson(SESSION_URL, ['token' => $this->token])
        ->assertOk()
        ->assertJsonPath('data.step', OnboardingStep::SettingPassword->value);

    expect($this->clinic->fresh()->onboarding_step)->toBe(OnboardingStep::SettingPassword);
});

it('devolve o passo em que o cadastro parou, sem reiniciá-lo', function (): void {
    $clinic = Clinic::factory()->create(['onboarding_step' => OnboardingStep::Preferences, 'onboarding_completed_at' => null]);
    $token = sessionInviteFor(sessionOwnerOf($clinic));

    $this->postJson(SESSION_URL, ['token' => $token])
        ->assertOk()
        ->assertJsonPath('data.step', OnboardingStep::Preferences->value);

    expect($clinic->fresh()->onboarding_step)->toBe(OnboardingStep::Preferences);
});

// ─── Uso único do convite ────────────────────────────────────────────────────

it('consome o convite na abertura e recusa o mesmo link uma segunda vez, sem mover o cadastro', function (): void {
    $this->postJson(SESSION_URL, ['token' => $this->token])->assertOk();

    expect(sessionInviteRow($this->owner->id)->used_at)->not->toBeNull();

    $this->postJson(SESSION_URL, ['token' => $this->token])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['token']]);

    expect($this->clinic->fresh()->onboarding_step)->toBe(OnboardingStep::SettingPassword);
});

// ─── Links que não valem ─────────────────────────────────────────────────────

it('recusa um token que não corresponde a convite nenhum', function (): void {
    $this->postJson(SESSION_URL, ['token' => Str::random(64)])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('details.token', ['Link inválido ou expirado. Solicite um novo convite.']);
});

it('recusa um token malformado', function (mixed $token): void {
    $this->postJson(SESSION_URL, ['token' => $token])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['token']]);
})->with([
    'ausente' => [null],
    'lista' => [['a', 'b']],
]);

it('recusa o convite depois de vencido o prazo de validade, sem queimá-lo', function (): void {
    $this->travelTo(now()->addMinutes(InvitationContext::CLINIC_ONBOARDING->expiresInMinutes())->addSecond());

    $this->postJson(SESSION_URL, ['token' => $this->token])
        ->assertUnprocessable()
        ->assertJsonPath('details.token', ['Link inválido ou expirado. Solicite um novo convite.']);

    expect(sessionInviteRow($this->owner->id)->used_at)->toBeNull();
});

it('aceita o convite no último instante antes de vencer', function (): void {
    $this->travelTo(now()->addMinutes(InvitationContext::CLINIC_ONBOARDING->expiresInMinutes())->subSecond());

    $this->postJson(SESSION_URL, ['token' => $this->token])->assertOk();
});

it('recusa o convite quando o dono dele já não existe', function (): void {
    $this->owner->forceDelete();

    $this->postJson(SESSION_URL, ['token' => $this->token])
        ->assertUnprocessable()
        ->assertJsonPath('details.token', ['Link inválido ou expirado. Solicite um novo convite.']);
});

// ─── Conta desativada ────────────────────────────────────────────────────────

it('recusa o convite do owner desativado sem queimá-lo nem avançar o cadastro, e o abre depois da reativação', function (): void {
    $this->owner->update(['is_active' => false]);

    $this->postJson(SESSION_URL, ['token' => $this->token])
        ->assertUnprocessable()
        ->assertJsonPath('details.token', ['Link inválido ou expirado. Solicite um novo convite.']);

    expect(sessionInviteRow($this->owner->id)->used_at)->toBeNull()
        ->and($this->clinic->fresh()->onboarding_step)->toBe(OnboardingStep::Registered);

    $this->owner->update(['is_active' => true]);

    $this->postJson(SESSION_URL, ['token' => $this->token])
        ->assertOk()
        ->assertJsonPath('data.step', OnboardingStep::SettingPassword->value);
});

// ─── Continuidade com o provisionamento ──────────────────────────────────────

it('abre a sessão a partir do link entregue pelo provisionamento da clínica', function (): void {
    $provisioned = app(ClinicProvisioningService::class)->provision(
        'Clínica Bem Estar',
        '11222333000181',
        'Ana Dona',
        'ana@clinica.com',
    );

    parse_str((string) parse_url($provisioned->invitationUrl, PHP_URL_QUERY), $query);

    $this->postJson(SESSION_URL, ['token' => $query['token']])
        ->assertOk()
        ->assertJsonStructure(['data' => SESSION_CONTRACT])
        ->assertJsonPath('data.step', OnboardingStep::SettingPassword->value);
});

it('abre a sessão pelo link do reenvio, e não mais pelo convite substituído', function (): void {
    $provisioning = app(ClinicProvisioningService::class);

    $provisioned = $provisioning->provision('Clínica Bem Estar', '11222333000181', 'Ana Dona', 'ana@clinica.com');
    parse_str((string) parse_url($provisioned->invitationUrl, PHP_URL_QUERY), $primeiro);

    $reenviado = $provisioning->resendInvitation('11222333000181');
    parse_str((string) parse_url($reenviado->invitationUrl, PHP_URL_QUERY), $segundo);

    $this->postJson(SESSION_URL, ['token' => $primeiro['token']])->assertUnprocessable();
    $this->postJson(SESSION_URL, ['token' => $segundo['token']])->assertOk();
});

// ─── Convite pendente numa clínica que já concluiu o cadastro ────────────────

/**
 * Owner de cadastro concluído que ainda tem um link de convite em aberto.
 *
 * @return array{0: Clinic, 1: User, 2: string}
 */
function sessionCompletedWithPendingInvite(): array
{
    $clinic = Clinic::factory()->create([
        'onboarding_step' => OnboardingStep::Completed,
        'onboarding_completed_at' => now(),
    ]);

    $owner = sessionOwnerOf($clinic);

    return [$clinic, $owner, sessionInviteFor($owner)];
}

it('recusa o convite ainda pendente de uma clínica com o cadastro concluído, sem emitir sessão, consumir o convite nem mover o passo', function (): void {
    [$clinic, $owner, $token] = sessionCompletedWithPendingInvite();

    $concluidoEm = $clinic->fresh()->onboarding_completed_at;

    $payload = $this->postJson(SESSION_URL, ['token' => $token])
        ->assertUnprocessable()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['token']])
        ->json();

    expect($payload)->not->toHaveKey('data')
        ->and(sessionInviteRow($owner->id)->used_at)->toBeNull()
        ->and($clinic->fresh()->onboarding_step)->toBe(OnboardingStep::Completed)
        ->and($clinic->fresh()->onboarding_completed_at->equalTo($concluidoEm))->toBeTrue();
});

it('recusa o convite da clínica concluída com a mesma resposta de um token desconhecido', function (): void {
    [, , $token] = sessionCompletedWithPendingInvite();

    $concluida = $this->postJson(SESSION_URL, ['token' => $token])->assertUnprocessable();
    $desconhecido = $this->postJson(SESSION_URL, ['token' => Str::random(64)])->assertUnprocessable();

    expect($concluida->json('message'))->toBe($desconhecido->json('message'))
        ->and($concluida->json('details.token'))->toBe($desconhecido->json('details.token'))
        ->and($concluida->getStatusCode())->toBe($desconhecido->getStatusCode());
});
