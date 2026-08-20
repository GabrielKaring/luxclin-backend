<?php

declare(strict_types=1);

use App\Enums\InvitationContext;
use App\Models\Clinic;
use App\Models\User;
use App\Notifications\InviteUserNotification;
use App\Notifications\PasswordResetNotification;
use App\Services\User\UserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

const COEXIST_RESET_URL = '/api/v1/auth/reset-password';

const COEXIST_SET_URL = '/api/v1/auth/set-password';

const COEXIST_INVITE_PASSWORD = 'SenhaDoConvite@2026';

const COEXIST_RESET_PASSWORD = 'SenhaDaRedefinicao@2026';

/**
 * Convidado com convite pendente de usuário interno, emitido pelo caminho real do
 * cadastro feito por um admin — o token em claro só existe no e-mail enviado.
 *
 * @return array{0: User, 1: string}
 */
function coexistInvitedUser(): array
{
    $admin = User::factory()->create(['clinic_id' => test()->clinic->id]);
    $admin->assignRole('admin');

    $invited = app(UserService::class)->create($admin, 'Bia Recepção', 'bia@clinica.com', 'receptionist');

    $token = '';

    Notification::assertSentTo(
        $invited,
        InviteUserNotification::class,
        function (InviteUserNotification $notification) use (&$token): bool {
            parse_str((string) parse_url((string) $notification->toMail()->actionUrl, PHP_URL_QUERY), $query);
            $token = (string) ($query['token'] ?? '');

            return true;
        },
    );

    return [$invited, $token];
}

function coexistRequestReset(string $email): string
{
    test()->postJson('/api/v1/auth/forgot-password', ['email' => $email])->assertOk();

    $user = User::query()->where('email', $email)->sole();
    $token = '';

    Notification::assertSentTo(
        $user,
        PasswordResetNotification::class,
        function (PasswordResetNotification $notification) use (&$token): bool {
            parse_str((string) parse_url((string) $notification->toMail()->actionUrl, PHP_URL_QUERY), $query);
            $token = (string) ($query['token'] ?? '');

            return true;
        },
    );

    return $token;
}

function coexistSetPassword(string $token, string $email): TestResponse
{
    return test()->postJson(COEXIST_SET_URL, [
        'token' => $token,
        'email' => $email,
        'password' => COEXIST_INVITE_PASSWORD,
        'password_confirmation' => COEXIST_INVITE_PASSWORD,
    ]);
}

function coexistReset(string $token): TestResponse
{
    return test()->postJson(COEXIST_RESET_URL, [
        'token' => $token,
        'password' => COEXIST_RESET_PASSWORD,
        'password_confirmation' => COEXIST_RESET_PASSWORD,
    ]);
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-08-20 09:00:00');
    Notification::fake();

    $this->clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    PassportProxyClient::configure();
});

it('guarda o convite pendente e a redefinição em prateleiras separadas', function (): void {
    [$invited, $inviteToken] = coexistInvitedUser();

    expect($inviteToken)->not->toBeEmpty();

    coexistRequestReset('bia@clinica.com');

    expect(DB::table('password_reset_tokens')->where('email', 'bia@clinica.com')->count())->toBe(1)
        ->and(DB::table('invitation_tokens')
            ->where('user_id', $invited->id)
            ->where('context', InvitationContext::PASSWORD_RESET->value)
            ->whereNull('used_at')
            ->count())->toBe(1);
});

it('deixa o convite pendente utilizável depois de concluída a redefinição', function (): void {
    [$invited, $inviteToken] = coexistInvitedUser();
    $resetToken = coexistRequestReset('bia@clinica.com');

    coexistReset($resetToken)->assertOk();

    expect(Hash::check(COEXIST_RESET_PASSWORD, (string) $invited->fresh()->password))->toBeTrue()
        ->and(DB::table('password_reset_tokens')->where('email', 'bia@clinica.com')->count())->toBe(1);

    coexistSetPassword($inviteToken, 'bia@clinica.com')
        ->assertOk()
        ->assertJsonPath('message', 'Senha definida com sucesso.');

    expect(Hash::check(COEXIST_INVITE_PASSWORD, (string) $invited->fresh()->password))->toBeTrue();
});

it('deixa a redefinição pendente utilizável depois de concluído o convite', function (): void {
    [$invited, $inviteToken] = coexistInvitedUser();
    $resetToken = coexistRequestReset('bia@clinica.com');

    coexistSetPassword($inviteToken, 'bia@clinica.com')->assertOk();

    expect($invited->fresh()->email_verified_at)->not->toBeNull()
        ->and(DB::table('invitation_tokens')
            ->where('user_id', $invited->id)
            ->whereNull('used_at')
            ->count())->toBe(1);

    coexistReset($resetToken)
        ->assertOk()
        ->assertJsonPath('data.message', 'Senha redefinida com sucesso.');

    expect(Hash::check(COEXIST_RESET_PASSWORD, (string) $invited->fresh()->password))->toBeTrue();
});

it('não usa o convite consumido como redefinição nem a redefinição consumida como convite', function (): void {
    [, $inviteToken] = coexistInvitedUser();
    $resetToken = coexistRequestReset('bia@clinica.com');

    coexistReset($resetToken)->assertOk();
    coexistSetPassword($inviteToken, 'bia@clinica.com')->assertOk();

    coexistReset($resetToken)
        ->assertUnprocessable()
        ->assertJsonPath('details.token', ['Link inválido ou expirado. Solicite uma nova redefinição de senha.']);

    coexistSetPassword($inviteToken, 'bia@clinica.com')
        ->assertUnprocessable()
        ->assertJsonPath('details.token', ['Link inválido ou expirado. Solicite um novo convite.']);
});

it('não aceita o token do convite na redefinição nem o da redefinição no convite', function (): void {
    [, $inviteToken] = coexistInvitedUser();
    $resetToken = coexistRequestReset('bia@clinica.com');

    coexistReset($inviteToken)
        ->assertUnprocessable()
        ->assertJsonPath('details.token', ['Link inválido ou expirado. Solicite uma nova redefinição de senha.']);

    coexistSetPassword($resetToken, 'bia@clinica.com')
        ->assertUnprocessable()
        ->assertJsonPath('details.token', ['Link inválido ou expirado. Solicite um novo convite.']);

    expect(DB::table('password_reset_tokens')->where('email', 'bia@clinica.com')->count())->toBe(1)
        ->and(DB::table('invitation_tokens')->whereNull('used_at')->count())->toBe(1);
});
