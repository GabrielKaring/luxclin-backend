<?php

declare(strict_types=1);

use App\Enums\BounceClassification;
use App\Models\Clinic;
use App\Models\UndeliverableAddress;
use App\Models\User;
use App\Notifications\InviteUserNotification;
use App\Services\Mail\DeliverabilityGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const RESEND_INVITE_NEW_PASSWORD = 'SenhaNova@2026';

function resendInviteMember(Clinic $clinic, string $role, array $attributes = []): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true, ...$attributes]);
    $user->assignRole($role);

    return $user;
}

function resendInvitePending(Clinic $clinic, string $role = 'receptionist', array $attributes = []): User
{
    return resendInviteMember($clinic, $role, ['email_verified_at' => null, ...$attributes]);
}

function resendInviteAs(User $author, string $inviteeId): TestResponse
{
    Passport::actingAs($author);

    return test()->postJson("/api/v1/users/{$inviteeId}/resend-invite");
}

/**
 * @return list<InviteUserNotification>
 */
function resendInviteNotificationsTo(User $invitee): array
{
    $sent = [];

    Notification::assertSentTo(
        $invitee,
        InviteUserNotification::class,
        function (InviteUserNotification $notification) use (&$sent): bool {
            $sent[] = $notification;

            return true;
        },
    );

    return $sent;
}

function resendInviteTokenOf(InviteUserNotification $notification): string
{
    parse_str((string) parse_url((string) $notification->toMail()->actionUrl, PHP_URL_QUERY), $query);

    return (string) $query['token'];
}

function resendInviteSetPassword(string $email, string $token): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/auth/set-password', [
        'token' => $token,
        'email' => $email,
        'password' => RESEND_INVITE_NEW_PASSWORD,
        'password_confirmation' => RESEND_INVITE_NEW_PASSWORD,
    ]);
}

/**
 * @return array{0: User, 1: string}
 */
function resendInviteInvitedWithToken(User $admin, string $email): array
{
    Passport::actingAs($admin);

    $inviteeId = test()->postJson('/api/v1/users', [
        'name' => 'Carla Souza',
        'email' => $email,
        'role' => 'receptionist',
    ])->assertCreated()->json('data.id');

    $invitee = User::query()->findOrFail($inviteeId);
    [$first] = resendInviteNotificationsTo($invitee);

    return [$invitee, resendInviteTokenOf($first)];
}

function resendInviteAssertUntouched(User $invitee, string $previousToken): void
{
    expect(Password::broker('invites')->tokenExists($invitee, $previousToken))->toBeTrue()
        ->and(Activity::query()->where('description', 'invite.resent')->exists())->toBeFalse();

    Notification::assertSentToTimes($invitee, InviteUserNotification::class, 1);
}

function resendInviteAssertTooManyRequests(TestResponse $response): void
{
    $response->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS');

    expect((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0);
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-10-21 10:00:00');
    Notification::fake();

    $this->clinic = Clinic::factory()->create(['name' => 'Clínica Bela Pele']);
    $this->admin = resendInviteMember($this->clinic, 'admin', ['name' => 'Maria Admin']);
});

describe('POST /api/v1/users/{user}/resend-invite — reenvio aceito', function (): void {
    it('responde 200 com o usuário ainda pendente e manda o convite com quem reenviou, a clínica e o papel do convidado', function (): void {
        $invitee = resendInvitePending($this->clinic, 'receptionist');

        resendInviteAs($this->admin, $invitee->id)
            ->assertOk()
            ->assertJsonPath('data.id', $invitee->id)
            ->assertJsonPath('data.pending_activation', true)
            ->assertJsonPath('data.roles', ['receptionist']);

        $sent = resendInviteNotificationsTo($invitee);

        expect($sent)->toHaveCount(1)
            ->and($sent[0]->toMail()->introLines[0])
            ->toBe('Maria Admin convidou você para a Clínica Bela Pele no Luxclin, como Recepcionista.');
    });

    it('permite ao owner reenviar o convite de outro owner', function (): void {
        $owner = resendInviteMember($this->clinic, 'owner');
        $invitedOwner = resendInvitePending($this->clinic, 'owner');

        resendInviteAs($owner, $invitedOwner->id)->assertOk();

        Notification::assertSentToTimes($invitedOwner, InviteUserNotification::class, 1);
    });

    it('invalida o link anterior no set-password e o link reenviado define a senha', function (): void {
        Passport::actingAs($this->admin);
        $inviteeId = $this->postJson('/api/v1/users', [
            'name' => 'Carla Souza',
            'email' => 'carla@luxclin.app.br',
            'role' => 'receptionist',
        ])->assertCreated()->json('data.id');
        $invitee = User::query()->findOrFail($inviteeId);

        resendInviteAs($this->admin, $inviteeId)->assertOk();

        [$first, $resent] = resendInviteNotificationsTo($invitee);

        resendInviteSetPassword($invitee->email, resendInviteTokenOf($first))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('token', 'details');

        resendInviteSetPassword($invitee->email, resendInviteTokenOf($resent))->assertOk();

        expect(Hash::check(RESEND_INVITE_NEW_PASSWORD, $invitee->refresh()->password))->toBeTrue();
    });

    it('grava cada reenvio na trilha de autenticação com o convidado como subject e o autor como causer', function (): void {
        $invitee = resendInvitePending($this->clinic);

        resendInviteAs($this->admin, $invitee->id)->assertOk();
        resendInviteAs($this->admin, $invitee->id)->assertOk();

        $entries = Activity::query()
            ->where('log_name', 'auth')
            ->where('description', 'invite.resent')
            ->get();

        expect($entries)->toHaveCount(2)
            ->and($entries->pluck('subject_id')->unique()->all())->toBe([$invitee->id])
            ->and($entries->pluck('subject_type')->unique()->all())->toBe([$invitee->getMorphClass()])
            ->and($entries->pluck('causer_id')->unique()->all())->toBe([$this->admin->id]);
    });
});

describe('POST /api/v1/users/{user}/resend-invite — reenvio recusado', function (): void {
    it('responde 404 sem enviar e-mail quando o convidado não existe para a clínica de quem chama', function (string $inviteeId): void {
        resendInviteAs($this->admin, $inviteeId)
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');

        Notification::assertNothingSent();
    })->with([
        'pendente de outra clínica' => fn (): string => resendInvitePending(Clinic::factory()->create())->id,
        'cliente do portal da mesma clínica' => fn (): string => resendInvitePending(test()->clinic, 'client')->id,
        'inexistente' => fn (): string => (string) Str::uuid(),
    ]);

    it('responde 403 sem enviar e-mail quando quem chama não pode reenviar aquele convite', function (string $authorRole, string $inviteeRole): void {
        $author = resendInviteMember($this->clinic, $authorRole);
        $invitee = resendInvitePending($this->clinic, $inviteeRole);

        resendInviteAs($author, $invitee->id)
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');

        Notification::assertNothingSent();
    })->with([
        'admin reenviando para owner' => ['admin', 'owner'],
        'profissional sem users.manage' => ['professional', 'receptionist'],
    ]);

    it('responde 409 sem enviar e-mail quando o convidado não está apto a receber o convite', function (array $attributes, string $message): void {
        $invitee = resendInviteMember($this->clinic, 'receptionist', $attributes);

        resendInviteAs($this->admin, $invitee->id)
            ->assertStatus(409)
            ->assertJsonPath('code', 'RESOURCE_CONFLICT')
            ->assertJsonPath('message', $message);

        Notification::assertNothingSent();
    })->with([
        'já ativou a conta' => [['email_verified_at' => '2026-10-01 09:00:00'], 'Este usuário já ativou a conta.'],
        'inativo e pendente' => [['email_verified_at' => null, 'is_active' => false], 'Reative o usuário antes de reenviar o convite.'],
    ]);
});

describe('POST /api/v1/users/{user}/resend-invite — envio impossível', function (): void {
    it('responde 422 com o e-mail devolvido e mantém o link anterior, sem trilha nem e-mail', function (array $bounce): void {
        [$invitee, $previousToken] = resendInviteInvitedWithToken($this->admin, 'carla@luxclin.app.br');
        UndeliverableAddress::factory()->create(['address' => 'carla@luxclin.app.br', ...$bounce]);

        resendInviteAs($this->admin, $invitee->id)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonPath('details.email', [DeliverabilityGuard::BLOCKED_ADDRESS_MESSAGE]);

        resendInviteAssertUntouched($invitee, $previousToken);
    })->with([
        'devolução permanente' => [[]],
        'devolução temporária ainda no prazo' => [['classification' => BounceClassification::Transient, 'blocked_until' => '2026-10-24 10:00:00']],
    ]);

    it('responde 500 MAIL_CONFIGURATION_ERROR e mantém o link anterior quando a configuração de envio é recusada', function (): void {
        [$invitee, $previousToken] = resendInviteInvitedWithToken($this->admin, 'carla@luxclin.app.br');

        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.url' => null,
            'mail.mailers.smtp.host' => 'smtp.resend.com',
            'app.frontend_url' => 'http://localhost:3000',
        ]);

        resendInviteAs($this->admin, $invitee->id)
            ->assertStatus(500)
            ->assertJsonPath('code', 'MAIL_CONFIGURATION_ERROR');

        resendInviteAssertUntouched($invitee, $previousToken);
    });
});

describe('POST /api/v1/users/{user}/resend-invite — limite de tentativas', function (): void {
    it('responde 429 com Retry-After na quarta tentativa em uma hora para o mesmo convidado', function (): void {
        $invitee = resendInvitePending($this->clinic);

        foreach (range(1, 3) as $attempt) {
            resendInviteAs($this->admin, $invitee->id)->assertOk();
        }

        resendInviteAssertTooManyRequests(resendInviteAs($this->admin, $invitee->id));

        Notification::assertSentToTimes($invitee, InviteUserNotification::class, 3);
    });

    it('não deixa quem chama de outra clínica esgotar o limite do convidado', function (): void {
        $invitee = resendInvitePending($this->clinic);
        $outsider = resendInviteMember(Clinic::factory()->create(), 'admin');

        foreach (range(1, 3) as $attempt) {
            resendInviteAs($outsider, $invitee->id)->assertNotFound();
        }

        resendInviteAs($this->admin, $invitee->id)->assertOk();
    });

    it('responde 429 com Retry-After no vigésimo primeiro reenvio do mesmo autor em uma hora', function (): void {
        $invitees = collect(range(1, 21))->map(fn (): User => resendInvitePending($this->clinic));

        $invitees->take(20)->each(fn (User $invitee) => resendInviteAs($this->admin, $invitee->id)->assertOk());

        resendInviteAssertTooManyRequests(resendInviteAs($this->admin, $invitees->last()->id));

        Notification::assertNothingSentTo($invitees->last());
    });
});
