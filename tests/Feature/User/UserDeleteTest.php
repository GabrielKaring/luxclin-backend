<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\ClinicRole;
use App\Enums\InvitationContext;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\User;
use App\Repositories\Contracts\InvitationTokenRepositoryInterface;
use App\Repositories\Contracts\TokenRepositoryInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\FailingSessionRevocationTokenRepository;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

const USER_DELETE_PASSWORD = 'SenhaAtual@2026';

const USER_DELETE_NEW_PASSWORD = 'SenhaNova@2026';

function userDeleteMember(Clinic $clinic, string $role, array $attributes = []): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true, ...$attributes]);
    $user->assignRole($role);

    return $user;
}

function userDeleteAs(User $actor, string $targetId): TestResponse
{
    Passport::actingAs($actor);

    return test()->deleteJson("/api/v1/users/{$targetId}");
}

/**
 * @return array{refresh_token: string, access_token_id: string}
 */
function userDeleteOpenSession(string $email): array
{
    app('auth')->forgetGuards();

    $data = test()->postJson('/api/v1/auth/login', ['email' => $email, 'password' => USER_DELETE_PASSWORD])
        ->assertOk()
        ->json('data');

    $payload = explode('.', (string) $data['access_token'])[1];
    $claims = json_decode((string) base64_decode(strtr($payload, '-_', '+/'), true), true);

    return ['refresh_token' => $data['refresh_token'], 'access_token_id' => $claims['jti']];
}

function userDeleteStorePendingLinks(User $user): void
{
    foreach (InvitationContext::cases() as $context) {
        app(InvitationTokenRepositoryInterface::class)->store($user->id, $context, "link-{$context->value}", now()->addMinutes(15));
    }
}

function userDeletePendingLinks(User $user): int
{
    return DB::table('invitation_tokens')->where('user_id', $user->id)->whereNull('used_at')->count();
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-10-22 10:00:00');
    Notification::fake();

    $this->clinic = Clinic::factory()->create();
    $this->admin = userDeleteMember($this->clinic, 'admin', ['name' => 'Maria Admin']);
});

describe('DELETE /api/v1/users/{user} — exclusão aceita', function (): void {
    it('responde 204 sem corpo, exclui logicamente e registra a exclusão na trilha com quem excluiu', function (): void {
        $target = userDeleteMember($this->clinic, 'receptionist', ['is_active' => false]);

        $response = userDeleteAs($this->admin, $target->id)->assertNoContent();

        $activity = Activity::query()
            ->where('subject_type', $target->getMorphClass())
            ->where('subject_id', $target->id)
            ->where('event', 'deleted')
            ->sole();

        expect($response->getContent())->toBe('')
            ->and(User::withTrashed()->find($target->id)->trashed())->toBeTrue()
            ->and($activity->causer_id)->toBe($this->admin->id);
    });

    it('revoga as sessões e descarta os links pendentes do excluído, que não renova, não define senha nem entra', function (): void {
        PassportProxyClient::configure();
        $target = userDeleteMember($this->clinic, 'receptionist', ['email' => 'carla@clinica.com', 'password' => USER_DELETE_PASSWORD]);
        $session = userDeleteOpenSession('carla@clinica.com');
        $target->forceFill(['is_active' => false])->save();
        userDeleteStorePendingLinks($target);
        $inviteToken = Password::broker('invites')->createToken($target);

        userDeleteAs($this->admin, $target->id)->assertNoContent();

        expect(DB::table('oauth_access_tokens')->where('id', $session['access_token_id'])->value('revoked'))->toBeTrue()
            ->and(DB::table('oauth_refresh_tokens')->where('access_token_id', $session['access_token_id'])->value('revoked'))->toBeTrue()
            ->and(userDeletePendingLinks($target))->toBe(0)
            ->and(DB::table('password_reset_tokens')->where('email', 'carla@clinica.com')->exists())->toBeFalse();

        app('auth')->forgetGuards();

        test()->postJson('/api/v1/auth/refresh', ['refresh_token' => $session['refresh_token']])
            ->assertUnauthorized()
            ->assertJsonPath('code', 'INVALID_CREDENTIALS');

        test()->postJson('/api/v1/auth/set-password', [
            'token' => $inviteToken,
            'email' => 'carla@clinica.com',
            'password' => USER_DELETE_NEW_PASSWORD,
            'password_confirmation' => USER_DELETE_NEW_PASSWORD,
        ])->assertUnprocessable();

        test()->postJson('/api/v1/auth/login', ['email' => 'carla@clinica.com', 'password' => USER_DELETE_PASSWORD])
            ->assertUnauthorized()
            ->assertJsonPath('code', 'INVALID_CREDENTIALS');
    });

    it('não exclui pela metade: se a revogação das sessões falha, o usuário, os links e o convite continuam como estavam', function (): void {
        $target = userDeleteMember($this->clinic, 'receptionist', ['is_active' => false]);
        userDeleteStorePendingLinks($target);
        $inviteToken = Password::broker('invites')->createToken($target);
        app()->bind(TokenRepositoryInterface::class, FailingSessionRevocationTokenRepository::class);

        userDeleteAs($this->admin, $target->id)->assertServerError();

        expect(User::query()->find($target->id))->not->toBeNull()
            ->and(userDeletePendingLinks($target))->toBe(count(InvitationContext::cases()))
            ->and(Password::broker('invites')->tokenExists($target, $inviteToken))->toBeTrue()
            ->and(Activity::query()->where('subject_id', $target->id)->where('event', 'deleted')->exists())->toBeFalse();
    });

    it('tira o excluído de Usuários e de Profissionais', function (): void {
        $target = User::factory()->professional($this->clinic)->create(['name' => 'Bruno Desligado', 'is_active' => false]);
        Passport::actingAs($this->admin);

        $listed = fn (): array => [
            collect($this->getJson('/api/v1/users?search=Bruno')->assertOk()->json('data'))->pluck('id')->all(),
            collect($this->getJson('/api/v1/professionals?search=Bruno')->assertOk()->json('data'))->pluck('id')->all(),
        ];

        expect($listed())->toBe([[$target->id], [$target->id]]);

        $this->deleteJson("/api/v1/users/{$target->id}")->assertNoContent();

        expect($listed())->toBe([[], []]);
    });

    it('mantém o e-mail do excluído ocupado para um novo convite', function (): void {
        $target = userDeleteMember($this->clinic, 'receptionist', ['email' => 'carla@clinica.com', 'is_active' => false]);
        userDeleteAs($this->admin, $target->id)->assertNoContent();

        $this->postJson('/api/v1/users', ['name' => 'Carla Nova', 'email' => 'carla@clinica.com', 'role' => 'receptionist'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonPath('details.email', ['E-mail já está em uso.']);
    });

    it('mantém o nome do profissional excluído no detalhe do agendamento dele', function (): void {
        $target = User::factory()->professional($this->clinic)->create(['name' => 'Bruno Desligado', 'is_active' => false]);
        $appointment = Appointment::factory()->create([
            'clinic_id' => $this->clinic->id,
            'professional_id' => $target->id,
            'client_id' => userDeleteMember($this->clinic, 'client')->id,
            'procedure_id' => Procedure::factory()->create(['clinic_id' => $this->clinic->id])->id,
            'status' => AppointmentStatus::Completed,
        ]);

        userDeleteAs($this->admin, $target->id)->assertNoContent();

        $this->getJson("/api/v1/appointments/{$appointment->id}")
            ->assertOk()
            ->assertJsonPath('data.professional', ['id' => $target->id, 'name' => 'Bruno Desligado']);
    });
});

describe('DELETE /api/v1/users/{user} — exclusão recusada', function (): void {
    it('responde 409 e não exclui quem ainda está ativo', function (): void {
        $target = userDeleteMember($this->clinic, 'receptionist');

        userDeleteAs($this->admin, $target->id)
            ->assertConflict()
            ->assertJsonPath('code', 'RESOURCE_CONFLICT')
            ->assertJsonPath('message', 'Desative o usuário antes de excluí-lo.');

        expect(User::query()->find($target->id))->not->toBeNull();
    });

    it('responde 403 e não exclui quando o alvo é owner, é o próprio usuário ou falta users.manage', function (string $actorRole, string $targetRole, bool $self): void {
        $actor = userDeleteMember($this->clinic, $actorRole);
        $target = $self ? $actor : userDeleteMember($this->clinic, $targetRole, ['is_active' => false]);

        userDeleteAs($actor, $target->id)
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');

        expect(User::query()->find($target->id))->not->toBeNull();
    })->with([
        'admin excluindo owner' => [ClinicRole::Admin->value, ClinicRole::Owner->value, false],
        'owner excluindo outro owner' => [ClinicRole::Owner->value, ClinicRole::Owner->value, false],
        'admin excluindo a si mesmo' => [ClinicRole::Admin->value, ClinicRole::Admin->value, true],
        'recepcionista sem users.manage' => [ClinicRole::Receptionist->value, ClinicRole::Professional->value, false],
    ]);

    it('responde 404 para usuário de outra clínica, inexistente, cliente do portal ou já excluído, sem excluir ninguém', function (Closure $targetOf): void {
        $targetId = $targetOf($this->clinic);
        $trashedBefore = User::onlyTrashed()->count();

        userDeleteAs($this->admin, $targetId)
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');

        expect(User::onlyTrashed()->count())->toBe($trashedBefore);
    })->with([
        'outra clínica' => [fn (Clinic $clinic): string => userDeleteMember(Clinic::factory()->create(), 'receptionist', ['is_active' => false])->id],
        'inexistente' => [fn (Clinic $clinic): string => (string) Str::uuid()],
        'cliente do portal' => [fn (Clinic $clinic): string => userDeleteMember($clinic, 'client', ['is_active' => false])->id],
        'já excluído' => [fn (Clinic $clinic): string => tap(userDeleteMember($clinic, 'receptionist', ['is_active' => false]))->delete()->id],
    ]);
});
