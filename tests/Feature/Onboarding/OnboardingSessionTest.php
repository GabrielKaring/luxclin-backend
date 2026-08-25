<?php

declare(strict_types=1);

use App\Enums\InvitationContext;
use App\Enums\OnboardingStep;
use App\Exceptions\ClinicProvisioningException;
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
function sessionInviteFor(User $owner, ?Carbon $expiresAt = null): string
{
    $token = Str::random(64);

    app(InvitationTokenRepositoryInterface::class)->store(
        $owner->id,
        InvitationContext::CLINIC_ONBOARDING,
        $token,
        $expiresAt ?? now()->addMinutes(InvitationContext::CLINIC_ONBOARDING->expiresInMinutes()),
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

it('devolve o contrato completo de sessão ao abrir um convite válido', function (): void {
    $this->postJson(SESSION_URL, ['token' => $this->token])
        ->assertOk()
        ->assertJsonStructure(['data' => SESSION_CONTRACT]);
});

it('emite a sessão com o mesmo tipo e validade de um login comum', function (): void {
    $data = $this->postJson(SESSION_URL, ['token' => $this->token])->assertOk()->json('data');

    expect($data['token_type'])->toBe('Bearer')
        ->and($data['refresh_token_expires_in'])->toBe(604800)
        ->and($data['expires_in'])->toBeGreaterThan(3500)
        ->and($data['expires_in'])->toBeLessThanOrEqual(3600);
});

it('emite uma sessão que autentica de fato o owner do convite', function (): void {
    $session = $this->postJson(SESSION_URL, ['token' => $this->token])->assertOk()->json('data');

    $this->withToken($session['access_token'])
        ->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.id', $this->owner->id)
        ->assertJsonPath('data.clinic_id', $this->clinic->id)
        ->assertJsonPath('data.roles', ['owner']);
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

it('mantém a conta pendente de ativação: a sessão não substitui a definição de senha', function (): void {
    $session = $this->postJson(SESSION_URL, ['token' => $this->token])->assertOk()->json('data');

    $this->withToken($session['access_token'])
        ->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.pending_activation', true)
        ->assertJsonPath('data.email_verified_at', null);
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

it('avança o cadastro de recém-registrado para a definição de senha', function (): void {
    $this->postJson(SESSION_URL, ['token' => $this->token])
        ->assertOk()
        ->assertJsonPath('data.step', OnboardingStep::SettingPassword->value);
});

it('persiste na clínica o passo alcançado ao abrir o convite', function (): void {
    $this->postJson(SESSION_URL, ['token' => $this->token])->assertOk();

    expect($this->clinic->fresh()->onboarding_step)->toBe(OnboardingStep::SettingPassword);
});

it('devolve o passo em que o cadastro parou, sem reiniciá-lo', function (OnboardingStep $step): void {
    $clinic = Clinic::factory()->create(['onboarding_step' => $step, 'onboarding_completed_at' => null]);
    $token = sessionInviteFor(sessionOwnerOf($clinic));

    $this->postJson(SESSION_URL, ['token' => $token])
        ->assertOk()
        ->assertJsonPath('data.step', $step->value);

    expect($clinic->fresh()->onboarding_step)->toBe($step);
})->with([
    'senha pendente' => [OnboardingStep::SettingPassword],
    'perfil pendente' => [OnboardingStep::ProfileSetup],
    'dados da clínica pendentes' => [OnboardingStep::ClinicSetup],
    'preferências pendentes' => [OnboardingStep::Preferences],
]);

// ─── Uso único do convite ────────────────────────────────────────────────────

it('recusa o mesmo link apresentado uma segunda vez', function (): void {
    $this->postJson(SESSION_URL, ['token' => $this->token])->assertOk();

    $this->postJson(SESSION_URL, ['token' => $this->token])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['token']]);
});

it('marca o convite como consumido ao abrir a sessão', function (): void {
    $this->postJson(SESSION_URL, ['token' => $this->token])->assertOk();

    expect(sessionInviteRow($this->owner->id)->used_at)->not->toBeNull();
});

it('entrega o convite a uma só de duas aberturas que o encontraram pendente ao mesmo tempo', function (): void {
    $invitations = app(InvitationTokenRepositoryInterface::class);
    $context = InvitationContext::CLINIC_ONBOARDING;

    // As duas chamadas leem a linha ainda pendente antes de qualquer consumo:
    // é a janela em que duas aberturas simultâneas se cruzam.
    expect($invitations->findPendingUserId($this->token, $context))->toBe($this->owner->id)
        ->and($invitations->findPendingUserId($this->token, $context))->toBe($this->owner->id);

    expect($invitations->consume($this->token, $context))->toBe($this->owner->id)
        ->and($invitations->consume($this->token, $context))->toBeNull();
});

it('não deixa o cadastro parado quando a segunda abertura é recusada', function (): void {
    $this->postJson(SESSION_URL, ['token' => $this->token])->assertOk();
    $this->postJson(SESSION_URL, ['token' => $this->token])->assertUnprocessable();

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
    'vazio' => [''],
    'ausente' => [null],
    'lista' => [['a', 'b']],
    'numérico' => [12345],
    'só espaços' => ['   '],
]);

it('recusa o convite depois de vencido o prazo de validade', function (): void {
    $this->travelTo(now()->addMinutes(InvitationContext::CLINIC_ONBOARDING->expiresInMinutes())->addSecond());

    $this->postJson(SESSION_URL, ['token' => $this->token])
        ->assertUnprocessable()
        ->assertJsonPath('details.token', ['Link inválido ou expirado. Solicite um novo convite.']);
});

it('aceita o convite no último instante antes de vencer', function (): void {
    $this->travelTo(now()->addMinutes(InvitationContext::CLINIC_ONBOARDING->expiresInMinutes())->subSecond());

    $this->postJson(SESSION_URL, ['token' => $this->token])->assertOk();
});

it('não queima o convite recusado por estar vencido', function (): void {
    $this->travelTo(now()->addMinutes(InvitationContext::CLINIC_ONBOARDING->expiresInMinutes())->addSecond());

    $this->postJson(SESSION_URL, ['token' => $this->token])->assertUnprocessable();

    expect(sessionInviteRow($this->owner->id)->used_at)->toBeNull();
});

it('recusa o convite quando o dono dele já não existe', function (): void {
    $this->owner->forceDelete();

    $this->postJson(SESSION_URL, ['token' => $this->token])
        ->assertUnprocessable()
        ->assertJsonPath('details.token', ['Link inválido ou expirado. Solicite um novo convite.']);
});

// ─── Convite de outro propósito ──────────────────────────────────────────────

it('recusa um convite gravado para outro contexto', function (): void {
    $token = Str::random(64);

    DB::table('invitation_tokens')->insert([
        'id' => (string) Str::uuid(),
        'user_id' => $this->owner->id,
        'context' => 'outro_contexto',
        'token_hash' => hash('sha256', $token),
        'expires_at' => now()->addHours(24),
        'used_at' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->postJson(SESSION_URL, ['token' => $token])
        ->assertUnprocessable()
        ->assertJsonPath('details.token', ['Link inválido ou expirado. Solicite um novo convite.']);
});

it('não consome o convite de outro contexto ao recusá-lo', function (): void {
    $token = Str::random(64);

    DB::table('invitation_tokens')->insert([
        'id' => (string) Str::uuid(),
        'user_id' => $this->owner->id,
        'context' => 'outro_contexto',
        'token_hash' => hash('sha256', $token),
        'expires_at' => now()->addHours(24),
        'used_at' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->postJson(SESSION_URL, ['token' => $token])->assertUnprocessable();

    expect(DB::table('invitation_tokens')->where('context', 'outro_contexto')->value('used_at'))->toBeNull();
});

// ─── Conta desativada ────────────────────────────────────────────────────────

it('recusa a abertura do convite de um owner desativado', function (): void {
    $this->owner->update(['is_active' => false]);

    $this->postJson(SESSION_URL, ['token' => $this->token])
        ->assertUnprocessable()
        ->assertJsonPath('details.token', ['Link inválido ou expirado. Solicite um novo convite.']);
});

it('não queima o convite do owner desativado', function (): void {
    $this->owner->update(['is_active' => false]);

    $this->postJson(SESSION_URL, ['token' => $this->token])->assertUnprocessable();

    expect(sessionInviteRow($this->owner->id)->used_at)->toBeNull();
});

it('abre o mesmo link depois que a conta do owner é reativada', function (): void {
    $this->owner->update(['is_active' => false]);
    $this->postJson(SESSION_URL, ['token' => $this->token])->assertUnprocessable();

    $this->owner->update(['is_active' => true]);

    $this->postJson(SESSION_URL, ['token' => $this->token])
        ->assertOk()
        ->assertJsonPath('data.step', OnboardingStep::SettingPassword->value);
});

it('não avança o cadastro da clínica cujo owner está desativado', function (): void {
    $this->owner->update(['is_active' => false]);

    $this->postJson(SESSION_URL, ['token' => $this->token])->assertUnprocessable();

    expect($this->clinic->fresh()->onboarding_step)->toBe(OnboardingStep::Registered);
});

// ─── Guarda do token ─────────────────────────────────────────────────────────

it('guarda apenas o resumo do convite, nunca o token em claro', function (): void {
    $row = sessionInviteRow($this->owner->id);

    expect($row->token_hash)->toBe(hash('sha256', $this->token))
        ->and(collect((array) $row)->filter(fn ($value): bool => $value === $this->token))->toBeEmpty();
});

it('mantém apenas o resumo do convite depois de consumido', function (): void {
    $this->postJson(SESSION_URL, ['token' => $this->token])->assertOk();

    expect(collect((array) sessionInviteRow($this->owner->id))->filter(fn ($value): bool => $value === $this->token))
        ->toBeEmpty();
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

it('devolve uma sessão nova ao owner que abriu o convite e a perdeu antes da senha', function (): void {
    $provisioning = app(ClinicProvisioningService::class);

    $provisioned = $provisioning->provision('Clínica Bem Estar', '11222333000181', 'Ana Dona', 'ana@clinica.com');
    parse_str((string) parse_url($provisioned->invitationUrl, PHP_URL_QUERY), $primeiro);

    $this->postJson(SESSION_URL, ['token' => $primeiro['token']])->assertOk();

    $reenviado = $provisioning->resendInvitation('11222333000181');
    parse_str((string) parse_url($reenviado->invitationUrl, PHP_URL_QUERY), $segundo);

    $this->postJson(SESSION_URL, ['token' => $segundo['token']])
        ->assertOk()
        ->assertJsonPath('data.step', OnboardingStep::SettingPassword->value);
});

it('recusa reenviar o convite de uma clínica cujo cadastro já foi concluído', function (): void {
    $provisioning = app(ClinicProvisioningService::class);

    $provisioned = $provisioning->provision('Clínica Bem Estar', '11222333000181', 'Ana Dona', 'ana@clinica.com');

    Clinic::query()->whereKey($provisioned->clinic->id)->update([
        'onboarding_step' => OnboardingStep::Completed->value,
        'onboarding_completed_at' => now(),
    ]);

    expect(fn () => $provisioning->resendInvitation('11222333000181'))
        ->toThrow(ClinicProvisioningException::class);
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

it('recusa o convite ainda pendente de uma clínica com o cadastro concluído', function (): void {
    [, , $token] = sessionCompletedWithPendingInvite();

    $this->postJson(SESSION_URL, ['token' => $token])
        ->assertUnprocessable()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['token']]);
});

it('não emite sessão alguma ao recusar o convite da clínica concluída', function (): void {
    [, , $token] = sessionCompletedWithPendingInvite();

    $payload = $this->postJson(SESSION_URL, ['token' => $token])->assertUnprocessable()->json();

    expect($payload)->not->toHaveKey('data');
});

it('não consome o convite recusado por a clínica já ter concluído o cadastro', function (): void {
    [, $owner, $token] = sessionCompletedWithPendingInvite();

    $this->postJson(SESSION_URL, ['token' => $token])->assertUnprocessable();

    expect(sessionInviteRow($owner->id)->used_at)->toBeNull();
});

it('não move o passo da clínica concluída ao recusar o convite', function (): void {
    [$clinic, , $token] = sessionCompletedWithPendingInvite();

    $concluidoEm = $clinic->fresh()->onboarding_completed_at;

    $this->postJson(SESSION_URL, ['token' => $token])->assertUnprocessable();

    expect($clinic->fresh()->onboarding_step)->toBe(OnboardingStep::Completed)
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

it('recusa o convite emitido antes da conclusão mesmo dentro do prazo de validade', function (): void {
    $clinic = Clinic::factory()->create([
        'onboarding_step' => OnboardingStep::Preferences,
        'onboarding_completed_at' => null,
    ]);
    $owner = sessionOwnerOf($clinic);
    $token = sessionInviteFor($owner, now()->addMinutes(InvitationContext::CLINIC_ONBOARDING->expiresInMinutes()));

    Clinic::query()->whereKey($clinic->id)->update([
        'onboarding_step' => OnboardingStep::Completed->value,
        'onboarding_completed_at' => now(),
    ]);

    Carbon::setTestNow(now()->addMinutes(5));

    $this->postJson(SESSION_URL, ['token' => $token])->assertUnprocessable();

    expect(sessionInviteRow($owner->id)->used_at)->toBeNull();
});
