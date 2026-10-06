<?php

declare(strict_types=1);

use App\Enums\InvitationContext;
use App\Models\Clinic;
use App\Models\User;
use App\Notifications\EmailChangeConfirmationNotification;
use App\Notifications\EmailChangeRequestedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const RESEND_EMAIL_CHANGE_URL = '/api/v1/me/email-change/resend';

const RESEND_REQUEST_URL = '/api/v1/me/email-change';

const RESEND_CONFIRM_URL = '/api/v1/auth/email-change/confirm';

const RESEND_PASSWORD = 'SenhaAtual@2026';

const RESEND_NEW_EMAIL = 'ana.nova@clinica.com';

const RESEND_IP = '203.0.113.20';

function resendUser(string $email): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId(test()->clinic->id);

    $user = User::factory()->create([
        'clinic_id' => test()->clinic->id,
        'email' => $email,
        'password' => RESEND_PASSWORD,
        'is_active' => true,
    ]);
    $user->assignRole('receptionist');

    return $user;
}

function resendRequestChange(User $user, string $ip = RESEND_IP): TestResponse
{
    Passport::actingAs($user);

    return test()->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson(RESEND_REQUEST_URL, ['email' => RESEND_NEW_EMAIL, 'current_password' => RESEND_PASSWORD]);
}

function resendPost(User $user, string $ip = RESEND_IP): TestResponse
{
    Passport::actingAs($user);

    return test()->withServerVariables(['REMOTE_ADDR' => $ip])->postJson(RESEND_EMAIL_CHANGE_URL);
}

/**
 * @return list<string>
 */
function resendTokensSentTo(string $address): array
{
    $tokens = [];

    Notification::assertSentOnDemand(
        EmailChangeConfirmationNotification::class,
        function (EmailChangeConfirmationNotification $notification, array $channels, AnonymousNotifiable $notifiable) use ($address, &$tokens): bool {
            if (($notifiable->routes['mail'] ?? null) !== $address) {
                return false;
            }

            parse_str((string) parse_url((string) $notification->toMail()->actionUrl, PHP_URL_QUERY), $query);
            $tokens[] = (string) $query['token'];

            return true;
        },
    );

    return $tokens;
}

function resendConfirm(string $token): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson(RESEND_CONFIRM_URL, ['token' => $token]);
}

function resendPendingTokenCount(User $user): int
{
    return DB::table('invitation_tokens')
        ->where('user_id', $user->id)
        ->where('context', InvitationContext::EMAIL_CHANGE->value)
        ->whereNull('used_at')
        ->count();
}

function resendAssertTooManyRequests(TestResponse $response): void
{
    $response->assertStatus(429)
        ->assertExactJson([
            'error' => true,
            'code' => 'TOO_MANY_REQUESTS',
            'message' => 'Muitas tentativas. Aguarde alguns instantes e tente de novo.',
        ]);

    expect((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0);
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-10-06 10:00:00');
    Notification::fake();

    $this->clinic = Clinic::factory()->create();
    $this->user = resendUser('ana@clinica.com');
});

describe('reenvio com troca pendente', function (): void {
    it('responde 202, deixa um único link pendente, e só o link reenviado confirma a troca', function (): void {
        resendRequestChange($this->user)->assertStatus(202);

        resendPost($this->user)
            ->assertStatus(202)
            ->assertExactJson(['data' => ['pending_email' => RESEND_NEW_EMAIL]]);

        [$oldToken, $newToken] = resendTokensSentTo(RESEND_NEW_EMAIL);

        expect($newToken)->not->toBe($oldToken)
            ->and(resendPendingTokenCount($this->user))->toBe(1);

        resendConfirm($oldToken)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'EMAIL_CHANGE_LINK_EXPIRED');

        resendConfirm($newToken)
            ->assertOk()
            ->assertExactJson(['data' => ['email' => RESEND_NEW_EMAIL]]);
    });

    it('manda de novo só o link ao endereço novo, sem repetir o aviso ao endereço atual', function (): void {
        resendRequestChange($this->user)->assertStatus(202);
        resendPost($this->user)->assertStatus(202);

        expect(resendTokensSentTo(RESEND_NEW_EMAIL))->toHaveCount(2);
        Notification::assertSentToTimes($this->user, EmailChangeRequestedNotification::class, 1);
    });
});

describe('reenvio recusado', function (): void {
    it('responde 409 RESOURCE_CONFLICT sem gerar link nem enviar e-mail quando não há troca pendente', function (): void {
        resendPost($this->user)
            ->assertStatus(409)
            ->assertJsonPath('error', true)
            ->assertJsonPath('code', 'RESOURCE_CONFLICT')
            ->assertJsonPath('message', 'Não há troca de e-mail pendente.');

        expect(resendPendingTokenCount($this->user))->toBe(0);
        Notification::assertNothingSent();
    });

    it('recusa com 401 o reenvio sem autenticação', function (): void {
        $this->postJson(RESEND_EMAIL_CHANGE_URL)
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');
    });
});

describe('teto de envios', function (): void {
    it('conta pedido e reenvio no mesmo teto de três por hora por usuário e barra a quarta chamada minutos depois', function (): void {
        resendRequestChange($this->user, '203.0.113.21')->assertStatus(202);
        resendRequestChange($this->user, '203.0.113.22')->assertStatus(202);
        resendPost($this->user, '203.0.113.23')->assertStatus(202);

        $this->travel(5)->minutes();

        resendAssertTooManyRequests(resendPost($this->user, '203.0.113.24'));
        expect(resendTokensSentTo(RESEND_NEW_EMAIL))->toHaveCount(3);
    });

    it('não divide o teto por usuário entre duas contas', function (): void {
        resendRequestChange($this->user)->assertStatus(202);
        resendPost($this->user)->assertStatus(202);
        resendPost($this->user)->assertStatus(202);

        $other = resendUser('bruno@clinica.com');

        resendRequestChange($other)->assertStatus(202);
    });

    it('barra a sexta chamada do mesmo IP no minuto mesmo vinda de contas diferentes', function (): void {
        foreach (range(1, 5) as $i) {
            resendRequestChange(resendUser("conta{$i}@clinica.com"))->assertStatus(202);
        }

        resendAssertTooManyRequests(resendRequestChange(resendUser('conta6@clinica.com')));

        resendRequestChange(resendUser('conta7@clinica.com'), '198.51.100.9')->assertStatus(202);
    });
});
