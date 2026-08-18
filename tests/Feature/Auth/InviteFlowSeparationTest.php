<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use App\Notifications\InviteUserNotification;
use App\Services\Clinic\ClinicProvisioningService;
use App\Services\User\UserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

const SET_PASSWORD_URL = '/api/v1/auth/set-password';

const ONBOARDING_SESSION_URL = '/api/v1/onboarding/session';

/**
 * Convite de cadastro de clínica, emitido pelo caminho real do provisionamento.
 *
 * @return array{0: User, 1: string}
 */
function separationOnboardingInvite(): array
{
    $provisioned = app(ClinicProvisioningService::class)->provision(
        'Clínica Bem Estar',
        '11222333000181',
        'Ana Dona',
        'ana@clinica.com',
    );

    parse_str((string) parse_url($provisioned->invitationUrl, PHP_URL_QUERY), $query);

    return [$provisioned->owner, $query['token']];
}

/**
 * Convite de usuário interno, emitido pelo caminho real do cadastro feito por um admin.
 *
 * @return array{0: User, 1: string}
 */
function separationInternalInvite(): array
{
    $clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $admin = User::factory()->create(['clinic_id' => $clinic->id]);
    $admin->assignRole('admin');

    $invited = app(UserService::class)->create($admin, 'Bia Recepção', 'bia@clinica.com', 'receptionist');

    $token = null;

    Notification::assertSentTo(
        $invited,
        InviteUserNotification::class,
        function (InviteUserNotification $notification) use (&$token): bool {
            parse_str((string) parse_url($notification->toMail()->actionUrl, PHP_URL_QUERY), $query);
            $token = $query['token'];

            return true;
        }
    );

    return [$invited, (string) $token];
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-08-18 09:00:00');
    Notification::fake();

    PassportProxyClient::configure();
});

// ─── Convite de cadastro de clínica não vale como convite de usuário interno ──

it('recusa na definição de senha o token emitido para o cadastro da clínica', function (): void {
    [$owner, $token] = separationOnboardingInvite();

    $this->postJson(SET_PASSWORD_URL, [
        'token' => $token,
        'email' => $owner->email,
        'password' => 'novaSenha@2026',
        'password_confirmation' => 'novaSenha@2026',
    ])
        ->assertUnprocessable()
        ->assertJsonPath('details.token', ['Link inválido ou expirado. Solicite um novo convite.']);
});

it('não troca a senha do owner ao recusar o token de cadastro na definição de senha', function (): void {
    [$owner, $token] = separationOnboardingInvite();
    $senhaAtual = $owner->password;

    $this->postJson(SET_PASSWORD_URL, [
        'token' => $token,
        'email' => $owner->email,
        'password' => 'novaSenha@2026',
        'password_confirmation' => 'novaSenha@2026',
    ])->assertUnprocessable();

    expect($owner->fresh()->password)->toBe($senhaAtual);
});

it('não confirma o e-mail do owner ao recusar o token de cadastro na definição de senha', function (): void {
    [$owner, $token] = separationOnboardingInvite();

    $this->postJson(SET_PASSWORD_URL, [
        'token' => $token,
        'email' => $owner->email,
        'password' => 'novaSenha@2026',
        'password_confirmation' => 'novaSenha@2026',
    ])->assertUnprocessable();

    expect($owner->fresh()->email_verified_at)->toBeNull();
});

it('mantém o convite de cadastro utilizável depois de recusado na definição de senha', function (): void {
    [$owner, $token] = separationOnboardingInvite();

    $this->postJson(SET_PASSWORD_URL, [
        'token' => $token,
        'email' => $owner->email,
        'password' => 'novaSenha@2026',
        'password_confirmation' => 'novaSenha@2026',
    ])->assertUnprocessable();

    $this->postJson(ONBOARDING_SESSION_URL, ['token' => $token])->assertOk();
});

// ─── Convite de usuário interno não abre a sessão de cadastro da clínica ──────

it('recusa na sessão de cadastro o token do convite de usuário interno', function (): void {
    [, $token] = separationInternalInvite();

    $this->postJson(ONBOARDING_SESSION_URL, ['token' => $token])
        ->assertUnprocessable()
        ->assertJsonPath('details.token', ['Link inválido ou expirado. Solicite um novo convite.']);
});

it('mantém o convite de usuário interno utilizável depois de recusado na sessão de cadastro', function (): void {
    [$invited, $token] = separationInternalInvite();

    $this->postJson(ONBOARDING_SESSION_URL, ['token' => $token])->assertUnprocessable();

    $this->postJson(SET_PASSWORD_URL, [
        'token' => $token,
        'email' => $invited->email,
        'password' => 'novaSenha@2026',
        'password_confirmation' => 'novaSenha@2026',
    ])->assertOk();
});
