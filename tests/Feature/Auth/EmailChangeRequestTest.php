<?php

declare(strict_types=1);

use App\Enums\InvitationContext;
use App\Models\Clinic;
use App\Models\UndeliverableAddress;
use App\Models\User;
use App\Notifications\EmailChangeConfirmationNotification;
use App\Notifications\EmailChangeRequestedNotification;
use App\Services\Mail\Contracts\MxResolverInterface;
use App\Services\Mail\DeliverabilityGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Tests\Support\FailingMailTransport;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

const EMAIL_CHANGE_URL = '/api/v1/me/email-change';

const EMAIL_CHANGE_PASSWORD = 'SenhaAtual@2026';

const EMAIL_CHANGE_CURRENT = 'ana@clinica.com';

const EMAIL_CHANGE_NEW = 'ana.nova@clinica.com';

function emailChangeUser(string $role, string $email = EMAIL_CHANGE_CURRENT): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId(test()->clinic->id);

    $user = User::factory()->create([
        'clinic_id' => test()->clinic->id,
        'email' => $email,
        'password' => EMAIL_CHANGE_PASSWORD,
        'is_active' => true,
    ]);
    $user->assignRole($role);

    return $user;
}

function emailChangePost(User $user, array $payload): TestResponse
{
    Passport::actingAs($user);

    return test()->postJson(EMAIL_CHANGE_URL, $payload);
}

function emailChangeTokenRows(User $user): Collection
{
    return DB::table('invitation_tokens')
        ->where('user_id', $user->id)
        ->where('context', InvitationContext::EMAIL_CHANGE->value)
        ->get();
}

/**
 * @return list<string>
 */
function emailChangeLinksSentTo(string $address): array
{
    $links = [];

    Notification::assertSentOnDemand(
        EmailChangeConfirmationNotification::class,
        function (EmailChangeConfirmationNotification $notification, array $channels, AnonymousNotifiable $notifiable) use ($address, &$links): bool {
            if (($notifiable->routes['mail'] ?? null) !== $address) {
                return false;
            }

            $links[] = (string) $notification->toMail()->actionUrl;

            return true;
        },
    );

    return $links;
}

function emailChangeTokenOf(string $link): string
{
    parse_str((string) parse_url($link, PHP_URL_QUERY), $query);

    return (string) ($query['token'] ?? '');
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-10-06 10:00:00');
    config(['app.frontend_url' => 'https://app.luxclin.test']);

    $this->clinic = Clinic::factory()->create();
    $this->user = emailChangeUser('receptionist');
});

describe('pedido aceito', function (): void {
    it('responde 202 com o endereço normalizado, envia o link ao endereço novo e avisa o endereço atual citando o novo', function (): void {
        Notification::fake();

        emailChangePost($this->user, ['email' => '  Ana.Nova@Clinica.COM ', 'current_password' => EMAIL_CHANGE_PASSWORD])
            ->assertStatus(202)
            ->assertExactJson(['data' => ['pending_email' => EMAIL_CHANGE_NEW]]);

        $links = emailChangeLinksSentTo(EMAIL_CHANGE_NEW);
        $token = emailChangeTokenOf($links[0]);
        $row = emailChangeTokenRows($this->user)->sole();

        expect($links)->toHaveCount(1)
            ->and($links[0])->toStartWith('https://app.luxclin.test/confirm-email-change?token=')
            ->and($token)->not->toBe('')
            ->and($row->token_hash)->toBe(hash('sha256', $token))
            ->and($row->used_at)->toBeNull()
            ->and(Carbon::parse($row->expires_at)->equalTo(now()->addMinutes(60)))->toBeTrue();

        Notification::assertSentTo(
            $this->user,
            EmailChangeRequestedNotification::class,
            fn (EmailChangeRequestedNotification $notification, array $channels, User $notifiable): bool => $notifiable->routeNotificationFor('mail') === EMAIL_CHANGE_CURRENT
                && str_contains(implode(' ', $notification->toMail()->introLines), EMAIL_CHANGE_NEW),
        );
    });

    it('mantém e-mail, verificação e ativação até a confirmação, mostra o pendente no /me e só aceita login pelo e-mail atual', function (): void {
        Notification::fake();
        PassportProxyClient::configure();
        $verifiedAt = $this->user->email_verified_at;

        emailChangePost($this->user, ['email' => EMAIL_CHANGE_NEW, 'current_password' => EMAIL_CHANGE_PASSWORD])
            ->assertStatus(202);

        app('auth')->forgetGuards();
        Passport::actingAs($this->user->fresh());

        $this->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.email', EMAIL_CHANGE_CURRENT)
            ->assertJsonPath('data.pending_email', EMAIL_CHANGE_NEW)
            ->assertJsonPath('data.pending_activation', false);

        expect($this->user->fresh()->email_verified_at?->equalTo($verifiedAt))->toBeTrue();

        app('auth')->forgetGuards();
        $this->postJson('/api/v1/auth/login', ['email' => EMAIL_CHANGE_CURRENT, 'password' => EMAIL_CHANGE_PASSWORD])
            ->assertOk();

        app('auth')->forgetGuards();
        $this->postJson('/api/v1/auth/login', ['email' => EMAIL_CHANGE_NEW, 'password' => EMAIL_CHANGE_PASSWORD])
            ->assertUnauthorized()
            ->assertJsonPath('code', 'INVALID_CREDENTIALS');
    });

    it('responde igual e faz os mesmos dois envios quando o endereço já pertence a outra conta', function (): void {
        Notification::fake();
        User::factory()->create(['clinic_id' => Clinic::factory()->create()->id, 'email' => EMAIL_CHANGE_NEW]);

        emailChangePost($this->user, ['email' => EMAIL_CHANGE_NEW, 'current_password' => EMAIL_CHANGE_PASSWORD])
            ->assertStatus(202)
            ->assertExactJson(['data' => ['pending_email' => EMAIL_CHANGE_NEW]]);

        expect(emailChangeLinksSentTo(EMAIL_CHANGE_NEW))->toHaveCount(1);
        Notification::assertSentTo($this->user, EmailChangeRequestedNotification::class);
        expect($this->user->fresh()->pending_email)->toBe(EMAIL_CHANGE_NEW);
    });

    it('substitui o pedido pendente: só o token do último pedido continua guardado e o pendente passa a ser o último endereço', function (): void {
        Notification::fake();

        emailChangePost($this->user, ['email' => 'primeiro@clinica.com', 'current_password' => EMAIL_CHANGE_PASSWORD])->assertStatus(202);
        emailChangePost($this->user, ['email' => 'segundo@clinica.com', 'current_password' => EMAIL_CHANGE_PASSWORD])->assertStatus(202);

        $lastToken = emailChangeTokenOf(emailChangeLinksSentTo('segundo@clinica.com')[0]);

        expect(emailChangeTokenRows($this->user)->pluck('token_hash')->all())->toBe([hash('sha256', $lastToken)])
            ->and($this->user->fresh()->pending_email)->toBe('segundo@clinica.com');
    });

    it('aceita o pedido de quem tem o papel client', function (): void {
        Notification::fake();
        $client = emailChangeUser('client', 'titular@clinica.com');

        emailChangePost($client, ['email' => 'titular.novo@clinica.com', 'current_password' => EMAIL_CHANGE_PASSWORD])
            ->assertStatus(202)
            ->assertJsonPath('data.pending_email', 'titular.novo@clinica.com');
    });
});

describe('pedido recusado', function (): void {
    it('recusa com 422 e não grava pendente, token nem envia e-mail quando :dataset', function (Closure $payload, string $field, ?string $message): void {
        Notification::fake();

        $response = emailChangePost($this->user, $payload())
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonValidationErrors([$field], 'details');

        if ($message !== null) {
            $response->assertJsonPath("details.{$field}", [$message]);
        }

        expect($this->user->fresh()->pending_email)->toBeNull()
            ->and(emailChangeTokenRows($this->user))->toBeEmpty();
        Notification::assertNothingSent();
    })->with([
        'a senha atual está errada' => [fn (): array => ['email' => EMAIL_CHANGE_NEW, 'current_password' => 'OutraSenha@2026'], 'current_password', 'A senha informada está incorreta.'],
        'o e-mail não é enviado' => [fn (): array => ['current_password' => EMAIL_CHANGE_PASSWORD], 'email', null],
        'o e-mail não tem formato de e-mail' => [fn (): array => ['email' => 'ana-sem-arroba', 'current_password' => EMAIL_CHANGE_PASSWORD], 'email', null],
        'o e-mail passa de 255 caracteres' => [fn (): array => ['email' => str_repeat('a', 60).'@'.implode('.', [str_repeat('b', 60), str_repeat('c', 60), str_repeat('d', 60), str_repeat('e', 60), 'com']), 'current_password' => EMAIL_CHANGE_PASSWORD], 'email', null],
        'o domínio do e-mail não publica MX' => [function (): array {
            app(MxResolverInterface::class)->withoutMx('sem-mx.com.br');

            return ['email' => 'ana@sem-mx.com.br', 'current_password' => EMAIL_CHANGE_PASSWORD];
        }, 'email', null],
        'o e-mail é o atual com outra caixa e espaços' => [fn (): array => ['email' => '  ANA@Clinica.com ', 'current_password' => EMAIL_CHANGE_PASSWORD], 'email', 'O novo e-mail é igual ao atual.'],
        'o e-mail está na lista de devolvidos' => [function (): array {
            UndeliverableAddress::factory()->create(['address' => 'devolvido@clinica.com']);

            return ['email' => 'devolvido@clinica.com', 'current_password' => EMAIL_CHANGE_PASSWORD];
        }, 'email', DeliverabilityGuard::BLOCKED_ADDRESS_MESSAGE],
    ]);

    it('recusa com 401 o pedido sem autenticação', function (): void {
        $this->postJson(EMAIL_CHANGE_URL, ['email' => EMAIL_CHANGE_NEW, 'current_password' => EMAIL_CHANGE_PASSWORD])
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');
    });

    it('responde 500 MAIL_CONFIGURATION_ERROR e não grava nada quando o mailer entregaria com o frontend inalcançável', function (): void {
        app('mail.manager')->extend(
            'email-change-undeliverable',
            fn (array $config): TransportInterface => new FailingMailTransport('não deveria ser chamado'),
        );
        config([
            'mail.default' => 'email-change-undeliverable',
            'mail.mailers.email-change-undeliverable' => ['transport' => 'email-change-undeliverable'],
            'app.frontend_url' => 'http://localhost:3000',
        ]);
        app('mail.manager')->forgetMailers();

        emailChangePost($this->user, ['email' => EMAIL_CHANGE_NEW, 'current_password' => EMAIL_CHANGE_PASSWORD])
            ->assertStatus(500)
            ->assertJsonPath('code', 'MAIL_CONFIGURATION_ERROR');

        expect($this->user->fresh()->pending_email)->toBeNull()
            ->and(emailChangeTokenRows($this->user))->toBeEmpty();
    });
});
