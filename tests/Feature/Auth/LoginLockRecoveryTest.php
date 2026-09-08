<?php

declare(strict_types=1);

use App\Enums\InvitationContext;
use App\Models\Clinic;
use App\Models\User;
use App\Notifications\LoginLockedNotification;
use App\Repositories\Contracts\InvitationTokenRepositoryInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

const RECOVERY_EMAIL = 'vitima@luxclin.app.br';

const RECOVERY_OLD_PASSWORD = 'SenhaAntiga@2026';

const RECOVERY_NEW_PASSWORD = 'SenhaNova@2026';

const RECOVERY_WRONG_PASSWORD = 'SenhaErrada@2026';

const RECOVERY_LINK_REFUSED = 'Link inválido ou expirado. Solicite uma nova redefinição de senha.';

/** Erros que travam a conta nestes testes; o valor real vem da configuração. */
const RECOVERY_LOCK_THRESHOLD = 3;

function recoveryUser(array $attributes = []): User
{
    return User::factory()->create(array_merge([
        'clinic_id' => test()->clinic->id,
        'email' => RECOVERY_EMAIL,
        'password' => RECOVERY_OLD_PASSWORD,
        'is_active' => true,
    ], $attributes));
}

function recoveryAttempt(string $password = RECOVERY_WRONG_PASSWORD, string $email = RECOVERY_EMAIL): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/auth/login', ['email' => $email, 'password' => $password]);
}

function recoveryFailures(int $times, string $email = RECOVERY_EMAIL): void
{
    for ($i = 0; $i < $times; $i++) {
        recoveryAttempt(RECOVERY_WRONG_PASSWORD, $email);
    }
}

function recoveryReset(string $token, string $password = RECOVERY_NEW_PASSWORD): TestResponse
{
    return test()->postJson('/api/v1/auth/reset-password', [
        'token' => $token,
        'password' => $password,
        'password_confirmation' => $password,
    ]);
}

function recoveryStoreToken(User $user, string $token, InvitationContext $context, ?Carbon $expiresAt = null): void
{
    app(InvitationTokenRepositoryInterface::class)->store(
        $user->id,
        $context,
        $token,
        $expiresAt ?? now()->addMinutes(60),
    );
}

/** Marca a conta como travada sem passar pelos erros, quando o cenário impede chegar lá. */
function recoveryForceLock(User $user): User
{
    $user->forceFill(['login_locked_at' => now()])->save();

    return $user->refresh();
}

/**
 * Token em claro do aviso de travamento: o banco guarda só o resumo, então o valor
 * precisa ser lido de onde o dono da conta o leria.
 */
function recoveryLockToken(User $user): string
{
    $token = '';

    Notification::assertSentTo(
        $user,
        LoginLockedNotification::class,
        function (LoginLockedNotification $notification) use (&$token): bool {
            parse_str((string) parse_url((string) $notification->toMail()->actionUrl, PHP_URL_QUERY), $query);
            $token = (string) ($query['token'] ?? '');

            return true;
        },
    );

    return $token;
}

/** Leva a conta ao travamento pelo caminho de produção e devolve o token do aviso. */
function recoveryLockAccount(): string
{
    recoveryFailures(RECOVERY_LOCK_THRESHOLD);

    return recoveryLockToken(test()->user);
}

function recoveryFresh(User $user): User
{
    return User::findOrFail($user->id);
}

function recoveryTokenRow(string $token): ?object
{
    return DB::table('invitation_tokens')->where('token_hash', hash('sha256', $token))->first();
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-08-20 09:00:00');

    $this->clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    PassportProxyClient::configure();
    Notification::fake();

    // O travamento nasce desligado; o limiar é encolhido e a espera afastada para que
    // o que está sob observação seja o caminho de volta da conta travada.
    config([
        'auth.login_throttle.lock_enabled' => true,
        'auth.login_throttle.lock_after_attempts' => RECOVERY_LOCK_THRESHOLD,
        'auth.login_throttle.max_attempts' => 100,
    ]);

    $this->user = recoveryUser();
});

// ─── A senha nova destrava a conta ────────────────────────────────────────────

it('destrava a conta ao concluir a redefinição pelo link do travamento', function (): void {
    $token = recoveryLockAccount();

    expect(recoveryFresh($this->user)->login_locked_at)->not->toBeNull();

    recoveryReset($token)->assertOk();

    expect(recoveryFresh($this->user)->login_locked_at)->toBeNull();
});

it('deixa a conta destravada autenticar com a senha nova', function (): void {
    $token = recoveryLockAccount();

    recoveryAttempt(RECOVERY_OLD_PASSWORD)->assertJsonPath('code', 'ACCOUNT_LOCKED');

    recoveryReset($token)->assertOk();

    recoveryAttempt(RECOVERY_NEW_PASSWORD)
        ->assertOk()
        ->assertJsonStructure(['data' => ['access_token', 'refresh_token']]);
});

it('mantém a conta ativa depois de destravada pela senha nova', function (): void {
    $token = recoveryLockAccount();

    recoveryReset($token)->assertOk();

    expect(recoveryFresh($this->user)->is_active)->toBeTrue();
});

it('recusa a senha antiga na conta que acabou de ser destravada', function (): void {
    $token = recoveryLockAccount();

    recoveryReset($token)->assertOk();

    recoveryAttempt(RECOVERY_OLD_PASSWORD)
        ->assertUnauthorized()
        ->assertJsonPath('code', 'INVALID_CREDENTIALS');
});

// ─── A redefinição zera os contadores da proteção ─────────────────────────────

it('deixa o dono entrar com a senha nova mesmo com uma espera em curso', function (): void {
    config(['auth.login_throttle.lock_enabled' => false, 'auth.login_throttle.max_attempts' => 3]);
    test()->freezeTime();

    recoveryFailures(3);
    recoveryAttempt()->assertStatus(429);

    $token = 'token-de-redefinicao';
    recoveryStoreToken($this->user, $token, InvitationContext::PASSWORD_RESET);

    recoveryReset($token)->assertOk();

    recoveryAttempt(RECOVERY_NEW_PASSWORD)
        ->assertOk()
        ->assertJsonStructure(['data' => ['access_token']]);
});

it('devolve a cota cheia de tentativas depois da redefinição concluída', function (): void {
    config(['auth.login_throttle.lock_enabled' => false, 'auth.login_throttle.max_attempts' => 3]);
    test()->freezeTime();

    recoveryFailures(3);

    $token = 'token-de-redefinicao';
    recoveryStoreToken($this->user, $token, InvitationContext::PASSWORD_RESET);
    recoveryReset($token)->assertOk();

    recoveryAttempt()->assertUnauthorized();
    recoveryAttempt()->assertUnauthorized();
    recoveryAttempt()->assertUnauthorized();

    recoveryAttempt()
        ->assertStatus(429)
        ->assertJsonPath('code', 'TOO_MANY_REQUESTS');
});

// ─── Conta desativada pelo admin segue recusada ───────────────────────────────

it('recusa o link na conta desativada pelo admin', function (InvitationContext $context): void {
    $user = recoveryForceLock(recoveryUser(['email' => 'inativa@luxclin.app.br', 'is_active' => false]));
    recoveryStoreToken($user, 'token-da-conta-inativa', $context);

    recoveryReset('token-da-conta-inativa')
        ->assertUnprocessable()
        ->assertJsonPath('details.token.0', RECOVERY_LINK_REFUSED);
})->with([
    InvitationContext::LOGIN_LOCK,
    InvitationContext::PASSWORD_RESET,
]);

it('não destrava a conta desativada pelo admin', function (): void {
    $user = recoveryForceLock(recoveryUser(['email' => 'inativa@luxclin.app.br', 'is_active' => false]));
    recoveryStoreToken($user, 'token-da-conta-inativa', InvitationContext::LOGIN_LOCK);

    recoveryReset('token-da-conta-inativa')->assertUnprocessable();

    expect(recoveryFresh($user)->login_locked_at)->not->toBeNull();
});

it('não grava a senha nova na conta desativada pelo admin', function (): void {
    $user = recoveryForceLock(recoveryUser(['email' => 'inativa@luxclin.app.br', 'is_active' => false]));
    recoveryStoreToken($user, 'token-da-conta-inativa', InvitationContext::LOGIN_LOCK);

    recoveryReset('token-da-conta-inativa')->assertUnprocessable();

    expect(Hash::check(RECOVERY_OLD_PASSWORD, recoveryFresh($user)->password))->toBeTrue();
});

it('preserva o link da conta desativada por não tê-lo consumido', function (): void {
    $user = recoveryForceLock(recoveryUser(['email' => 'inativa@luxclin.app.br', 'is_active' => false]));
    recoveryStoreToken($user, 'token-da-conta-inativa', InvitationContext::LOGIN_LOCK);

    recoveryReset('token-da-conta-inativa')->assertUnprocessable();

    expect(recoveryTokenRow('token-da-conta-inativa')?->used_at)->toBeNull();
});

// ─── Link que não vale não destrava nem zera nada ─────────────────────────────

it('não destrava a conta com token que não existe', function (): void {
    recoveryLockAccount();

    recoveryReset('token-que-nunca-foi-emitido')
        ->assertUnprocessable()
        ->assertJsonPath('details.token.0', RECOVERY_LINK_REFUSED);

    expect(recoveryFresh($this->user)->login_locked_at)->not->toBeNull();
});

it('não destrava a conta com o link de travamento já expirado', function (): void {
    $user = recoveryForceLock($this->user);
    recoveryStoreToken($user, 'token-vencido', InvitationContext::LOGIN_LOCK, now()->subMinute());

    recoveryReset('token-vencido')->assertUnprocessable();

    expect(recoveryFresh($user)->login_locked_at)->not->toBeNull();
});

it('não destrava a conta com o link de travamento já usado', function (): void {
    $token = recoveryLockAccount();

    recoveryReset($token)->assertOk();
    recoveryForceLock($this->user);

    recoveryReset($token, 'OutraSenha@2026')->assertUnprocessable();

    expect(recoveryFresh($this->user)->login_locked_at)->not->toBeNull();
});

it('não zera os contadores da proteção quando o link é recusado', function (): void {
    config(['auth.login_throttle.lock_enabled' => false, 'auth.login_throttle.max_attempts' => 3]);
    test()->freezeTime();

    recoveryFailures(3);

    recoveryReset('token-que-nunca-foi-emitido')->assertUnprocessable();

    recoveryAttempt(RECOVERY_OLD_PASSWORD)
        ->assertStatus(429)
        ->assertJsonPath('code', 'TOO_MANY_REQUESTS');
});

// ─── O convite de onboarding não serve para redefinir senha ───────────────────

it('recusa no reset de senha o token do convite de onboarding', function (): void {
    recoveryStoreToken($this->user, 'token-de-onboarding', InvitationContext::CLINIC_ONBOARDING);

    recoveryReset('token-de-onboarding')
        ->assertUnprocessable()
        ->assertJsonPath('details.token.0', RECOVERY_LINK_REFUSED);
});

it('não consome o convite de onboarding apresentado ao reset de senha', function (): void {
    recoveryStoreToken($this->user, 'token-de-onboarding', InvitationContext::CLINIC_ONBOARDING);

    recoveryReset('token-de-onboarding')->assertUnprocessable();

    expect(recoveryTokenRow('token-de-onboarding')?->used_at)->toBeNull();
});

it('não troca a senha com o token do convite de onboarding', function (): void {
    recoveryStoreToken($this->user, 'token-de-onboarding', InvitationContext::CLINIC_ONBOARDING);

    recoveryReset('token-de-onboarding')->assertUnprocessable();

    expect(Hash::check(RECOVERY_OLD_PASSWORD, recoveryFresh($this->user)->password))->toBeTrue();
});

it('não destrava a conta com o token do convite de onboarding', function (): void {
    recoveryLockAccount();
    recoveryStoreToken($this->user, 'token-de-onboarding', InvitationContext::CLINIC_ONBOARDING);

    recoveryReset('token-de-onboarding')->assertUnprocessable();

    expect(recoveryFresh($this->user)->login_locked_at)->not->toBeNull();
});

// ─── Definir senha pelo convite não é caminho de volta ────────────────────────

it('não destrava a conta ao definir senha pelo convite', function (): void {
    recoveryLockAccount();

    $token = Password::broker('invites')->createToken(recoveryFresh($this->user));

    test()->postJson('/api/v1/auth/set-password', [
        'token' => $token,
        'email' => RECOVERY_EMAIL,
        'password' => RECOVERY_NEW_PASSWORD,
        'password_confirmation' => RECOVERY_NEW_PASSWORD,
    ])->assertOk();

    expect(recoveryFresh($this->user)->login_locked_at)->not->toBeNull();
});

it('mantém a conta travada recusando o login depois da senha definida pelo convite', function (): void {
    recoveryLockAccount();

    $token = Password::broker('invites')->createToken(recoveryFresh($this->user));

    test()->postJson('/api/v1/auth/set-password', [
        'token' => $token,
        'email' => RECOVERY_EMAIL,
        'password' => RECOVERY_NEW_PASSWORD,
        'password_confirmation' => RECOVERY_NEW_PASSWORD,
    ])->assertOk();

    recoveryAttempt(RECOVERY_NEW_PASSWORD)
        ->assertUnauthorized()
        ->assertJsonPath('code', 'ACCOUNT_LOCKED');
});
