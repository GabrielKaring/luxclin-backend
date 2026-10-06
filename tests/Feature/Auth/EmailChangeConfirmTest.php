<?php

declare(strict_types=1);

use App\Enums\InvitationContext;
use App\Models\Clinic;
use App\Models\User;
use App\Notifications\EmailChangeConfirmationNotification;
use App\Repositories\Contracts\InvitationTokenRepositoryInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

const CONFIRM_EMAIL_URL = '/api/v1/auth/email-change/confirm';

const CONFIRM_PASSWORD = 'SenhaAtual@2026';

const CONFIRM_OLD_EMAIL = 'ana@clinica.com';

const CONFIRM_NEW_EMAIL = 'ana.nova@clinica.com';

const CONFIRM_EXPIRED_MESSAGE = 'Este link expirou ou não é mais válido. Peça um novo em Configurações → Segurança.';

const CONFIRM_USED_MESSAGE = 'Este link já foi usado.';

const CONFIRM_TAKEN_MESSAGE = 'Este endereço passou a ser usado por outra conta. Seu e-mail atual continua valendo.';

function confirmPost(?string $token): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson(CONFIRM_EMAIL_URL, $token === null ? [] : ['token' => $token]);
}

function confirmRequestChange(User $user, string $email): string
{
    Passport::actingAs($user);

    test()->postJson('/api/v1/me/email-change', ['email' => $email, 'current_password' => CONFIRM_PASSWORD])
        ->assertStatus(202);

    $link = '';
    Notification::assertSentOnDemand(
        EmailChangeConfirmationNotification::class,
        function (EmailChangeConfirmationNotification $notification, array $channels, AnonymousNotifiable $notifiable) use ($email, &$link): bool {
            if (($notifiable->routes['mail'] ?? null) !== $email) {
                return false;
            }

            $link = (string) $notification->toMail()->actionUrl;

            return true;
        },
    );

    parse_str((string) parse_url($link, PHP_URL_QUERY), $query);

    return (string) $query['token'];
}

function confirmPendingChange(User $user, string $token, ?Carbon $expiresAt = null, string $email = CONFIRM_NEW_EMAIL): void
{
    $user->forceFill(['pending_email' => $email])->save();

    app(InvitationTokenRepositoryInterface::class)->store(
        $user->id,
        InvitationContext::EMAIL_CHANGE,
        $token,
        $expiresAt ?? now()->addMinutes(60),
    );
}

function confirmStoreToken(User $user, InvitationContext $context, string $token): void
{
    app(InvitationTokenRepositoryInterface::class)->store($user->id, $context, $token, now()->addMinutes(15));
}

/**
 * @return array{access_token: string, refresh_token: string}
 */
function confirmOpenSession(string $email): array
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/auth/login', ['email' => $email, 'password' => CONFIRM_PASSWORD])
        ->assertOk()
        ->json('data');
}

function confirmLogin(string $email): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/auth/login', ['email' => $email, 'password' => CONFIRM_PASSWORD]);
}

function confirmResetWith(string $token): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/auth/reset-password', [
        'token' => $token,
        'password' => 'SenhaNova@2026',
        'password_confirmation' => 'SenhaNova@2026',
    ]);
}

function confirmEmailChangeRows(User $user): int
{
    return DB::table('invitation_tokens')
        ->where('user_id', $user->id)
        ->where('context', InvitationContext::EMAIL_CHANGE->value)
        ->count();
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-10-06 10:00:00');
    Notification::fake();
    PassportProxyClient::configure();

    $this->clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->user = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => CONFIRM_OLD_EMAIL,
        'password' => CONFIRM_PASSWORD,
        'is_active' => true,
    ]);
    $this->user->assignRole('receptionist');
});

describe('confirmação aceita', function (): void {
    it('troca o e-mail pelo pendente sem sessão, derruba as sessões, invalida os links de senha do endereço antigo e passa o login para o endereço novo', function (): void {
        $session = confirmOpenSession(CONFIRM_OLD_EMAIL);
        $token = confirmRequestChange($this->user, CONFIRM_NEW_EMAIL);
        confirmStoreToken($this->user, InvitationContext::PASSWORD_RESET, 'reset-enviado-ao-antigo');
        confirmStoreToken($this->user, InvitationContext::LOGIN_LOCK, 'desbloqueio-enviado-ao-antigo');

        confirmPost($token)
            ->assertOk()
            ->assertExactJson(['data' => ['email' => CONFIRM_NEW_EMAIL]]);

        $user = $this->user->fresh();
        expect($user->email)->toBe(CONFIRM_NEW_EMAIL)
            ->and($user->pending_email)->toBeNull()
            ->and(DB::table('invitation_tokens')->where('token_hash', hash('sha256', $token))->value('used_at'))->not->toBeNull();

        app('auth')->forgetGuards();
        expect($this->withToken($session['access_token'])->getJson('/api/v1/me')->getStatusCode())->toBe(401);
        app('auth')->forgetGuards();
        $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $session['refresh_token']])->assertUnauthorized();

        confirmResetWith('reset-enviado-ao-antigo')->assertUnprocessable();
        confirmResetWith('desbloqueio-enviado-ao-antigo')->assertUnprocessable();

        confirmLogin(CONFIRM_OLD_EMAIL)->assertUnauthorized()->assertJsonPath('code', 'INVALID_CREDENTIALS');
        confirmLogin(CONFIRM_NEW_EMAIL)->assertOk();

        $trail = Activity::query()
            ->where('subject_id', $this->user->id)
            ->where('properties->attributes->email', CONFIRM_NEW_EMAIL)
            ->sole();
        expect($trail->properties['old']['email'])->toBe(CONFIRM_OLD_EMAIL);
    });
});

describe('link recusado', function (): void {
    it('recusa com EMAIL_CHANGE_LINK_EXPIRED e mantém o e-mail quando :dataset', function (Closure $tokenFor): void {
        $token = $tokenFor($this->user);

        confirmPost($token)
            ->assertUnprocessable()
            ->assertExactJson(['error' => true, 'code' => 'EMAIL_CHANGE_LINK_EXPIRED', 'message' => CONFIRM_EXPIRED_MESSAGE]);

        expect($this->user->fresh()->email)->toBe(CONFIRM_OLD_EMAIL);
    })->with([
        'o token nunca existiu' => [fn (User $user): string => 'token-que-nunca-existiu'],
        'o token venceu' => [function (User $user): string {
            confirmPendingChange($user, 'token-vencido', now()->subMinute());

            return 'token-vencido';
        }],
        'o link foi substituído por um pedido mais novo' => [function (User $user): string {
            $first = confirmRequestChange($user, 'primeiro@clinica.com');
            confirmRequestChange($user, 'segundo@clinica.com');

            return $first;
        }],
    ]);

    it('recusa com EMAIL_CHANGE_LINK_EXPIRED e não consome o token quando a conta não tem mais troca pendente', function (): void {
        confirmPendingChange($this->user, 'token-vivo');
        $this->user->forceFill(['pending_email' => null])->save();

        confirmPost('token-vivo')
            ->assertUnprocessable()
            ->assertJsonPath('code', 'EMAIL_CHANGE_LINK_EXPIRED');

        expect($this->user->fresh()->email)->toBe(CONFIRM_OLD_EMAIL)
            ->and(DB::table('invitation_tokens')->where('token_hash', hash('sha256', 'token-vivo'))->value('used_at'))->toBeNull();
    });

    it('recusa com EMAIL_CHANGE_LINK_EXPIRED, não consome o token e mantém a troca pendente quando a conta está inativa', function (): void {
        confirmPendingChange($this->user, 'token-de-conta-inativa');
        $this->user->forceFill(['is_active' => false])->save();

        confirmPost('token-de-conta-inativa')
            ->assertUnprocessable()
            ->assertExactJson(['error' => true, 'code' => 'EMAIL_CHANGE_LINK_EXPIRED', 'message' => CONFIRM_EXPIRED_MESSAGE]);

        $user = $this->user->fresh();
        expect($user->email)->toBe(CONFIRM_OLD_EMAIL)
            ->and($user->pending_email)->toBe(CONFIRM_NEW_EMAIL)
            ->and(DB::table('invitation_tokens')->where('token_hash', hash('sha256', 'token-de-conta-inativa'))->value('used_at'))->toBeNull();
    });

    it('recusa com EMAIL_CHANGE_LINK_USED o link já usado, :dataset', function (int $minutesLater): void {
        confirmPendingChange($this->user, 'token-usado');
        confirmPost('token-usado')->assertOk();

        Carbon::setTestNow(now()->addMinutes($minutesLater));

        confirmPost('token-usado')
            ->assertUnprocessable()
            ->assertExactJson(['error' => true, 'code' => 'EMAIL_CHANGE_LINK_USED', 'message' => CONFIRM_USED_MESSAGE]);
    })->with([
        'ainda dentro da validade' => [1],
        'mesmo depois de vencido' => [61],
    ]);

    it('recusa com VALIDATION_ERROR quando o token não é enviado', function (): void {
        confirmPost(null)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonValidationErrors(['token'], 'details');
    });
});

describe('endereço tomado por outra conta', function (): void {
    it('recusa com EMAIL_ADDRESS_TAKEN, mantém o e-mail atual, descarta a troca e o link reaberto passa a dar EMAIL_CHANGE_LINK_USED quando :dataset', function (Closure $takeAddress): void {
        confirmPendingChange($this->user, 'token-do-endereco-tomado');
        $takeAddress();

        confirmPost('token-do-endereco-tomado')
            ->assertUnprocessable()
            ->assertExactJson(['error' => true, 'code' => 'EMAIL_ADDRESS_TAKEN', 'message' => CONFIRM_TAKEN_MESSAGE]);

        $user = $this->user->fresh();
        expect($user->email)->toBe(CONFIRM_OLD_EMAIL)
            ->and($user->pending_email)->toBeNull();

        confirmPost('token-do-endereco-tomado')->assertJsonPath('code', 'EMAIL_CHANGE_LINK_USED');
    })->with([
        'a outra conta está ativa' => [fn () => User::factory()->create(['clinic_id' => Clinic::factory()->create()->id, 'email' => CONFIRM_NEW_EMAIL])],
        'a outra conta foi excluída' => [fn () => User::factory()->create(['clinic_id' => Clinic::factory()->create()->id, 'email' => CONFIRM_NEW_EMAIL])->delete()],
    ]);
});

it('a redefinição de senha descarta a troca pendente e o link de troca passa a dar EMAIL_CHANGE_LINK_EXPIRED', function (): void {
    $token = confirmRequestChange($this->user, CONFIRM_NEW_EMAIL);
    confirmStoreToken($this->user, InvitationContext::PASSWORD_RESET, 'token-de-redefinicao');

    confirmResetWith('token-de-redefinicao')->assertOk();

    expect($this->user->fresh()->pending_email)->toBeNull()
        ->and(confirmEmailChangeRows($this->user))->toBe(0);

    confirmPost($token)->assertJsonPath('code', 'EMAIL_CHANGE_LINK_EXPIRED');
    expect($this->user->fresh()->email)->toBe(CONFIRM_OLD_EMAIL);
});
