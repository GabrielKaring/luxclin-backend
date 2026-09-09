<?php

declare(strict_types=1);

use App\Enums\InvitationContext;
use App\Enums\OnboardingStep;
use App\Models\Clinic;
use App\Models\User;
use App\Repositories\Contracts\InvitationTokenRepositoryInterface;
use App\Repositories\Contracts\LoginAuditLogRepositoryInterface;
use App\Services\Clinic\ClinicOnboardingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\FailingLoginAuditLogRepository;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

const PASSWORD_TRAIL_OLD = 'SenhaAntiga@2026';

const PASSWORD_TRAIL_NEW = 'SenhaNova@2026';

/**
 * @return Collection<int, Activity>
 */
function passwordTrailEntries(): Collection
{
    return Activity::query()
        ->where('log_name', 'auth')
        ->where('description', 'password.changed')
        ->orderBy('id')
        ->get();
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    PassportProxyClient::configure();
});

describe('troca autenticada', function (): void {
    beforeEach(function (): void {
        $this->user = User::factory()->create([
            'clinic_id' => $this->clinic->id,
            'email' => 'ana@clinica.com',
            'password' => PASSWORD_TRAIL_OLD,
            'is_active' => true,
        ]);
    });

    it('registra a troca com origem change e sem exigir primeiro acesso', function (): void {
        app('auth')->forgetGuards();
        $sessao = test()->postJson('/api/v1/auth/login', [
            'email' => 'ana@clinica.com',
            'password' => PASSWORD_TRAIL_OLD,
        ])->assertOk()->json('data.access_token');

        app('auth')->forgetGuards();
        test()->withToken($sessao)->postJson('/api/v1/auth/change-password', [
            'current_password' => PASSWORD_TRAIL_OLD,
            'password' => PASSWORD_TRAIL_NEW,
            'password_confirmation' => PASSWORD_TRAIL_NEW,
        ])->assertOk();

        $entry = passwordTrailEntries()->sole();

        expect($entry->properties['origin'])->toBe('change')
            ->and($entry->properties['first_access'])->toBeFalse()
            ->and($entry->subject_id)->toBe($this->user->id)
            ->and($entry->causer_id)->toBe($this->user->id);
    });

    it('mantém a senha gravada quando a trilha falha na troca autenticada', function (): void {
        app()->instance(LoginAuditLogRepositoryInterface::class, new FailingLoginAuditLogRepository);

        app('auth')->forgetGuards();
        $sessao = test()->postJson('/api/v1/auth/login', [
            'email' => 'ana@clinica.com',
            'password' => PASSWORD_TRAIL_OLD,
        ])->assertOk()->json('data.access_token');

        app('auth')->forgetGuards();
        test()->withToken($sessao)->postJson('/api/v1/auth/change-password', [
            'current_password' => PASSWORD_TRAIL_OLD,
            'password' => PASSWORD_TRAIL_NEW,
            'password_confirmation' => PASSWORD_TRAIL_NEW,
        ])->assertOk();

        expect(Hash::check(PASSWORD_TRAIL_NEW, (string) $this->user->fresh()->password))->toBeTrue();
    });
});

describe('redefinição por link', function (): void {
    beforeEach(function (): void {
        $this->user = User::factory()->create([
            'clinic_id' => $this->clinic->id,
            'email' => 'bruna@clinica.com',
            'password' => PASSWORD_TRAIL_OLD,
            'is_active' => true,
        ]);
    });

    it('registra a redefinição com origem reset e sem exigir primeiro acesso', function (): void {
        app(InvitationTokenRepositoryInterface::class)->store(
            $this->user->id,
            InvitationContext::PASSWORD_RESET,
            'token-valido',
            now()->addMinutes(15),
        );

        test()->postJson('/api/v1/auth/reset-password', [
            'token' => 'token-valido',
            'password' => PASSWORD_TRAIL_NEW,
            'password_confirmation' => PASSWORD_TRAIL_NEW,
        ])->assertOk();

        $entry = passwordTrailEntries()->sole();

        expect($entry->properties['origin'])->toBe('reset')
            ->and($entry->properties['first_access'])->toBeFalse()
            ->and($entry->subject_id)->toBe($this->user->id)
            ->and($entry->causer_id)->toBe($this->user->id);
    });

    it('mantém a senha gravada quando a trilha falha na redefinição', function (): void {
        app(InvitationTokenRepositoryInterface::class)->store(
            $this->user->id,
            InvitationContext::PASSWORD_RESET,
            'token-valido',
            now()->addMinutes(15),
        );
        app()->instance(LoginAuditLogRepositoryInterface::class, new FailingLoginAuditLogRepository);

        test()->postJson('/api/v1/auth/reset-password', [
            'token' => 'token-valido',
            'password' => PASSWORD_TRAIL_NEW,
            'password_confirmation' => PASSWORD_TRAIL_NEW,
        ])->assertOk();

        expect(Hash::check(PASSWORD_TRAIL_NEW, (string) $this->user->fresh()->password))->toBeTrue();
    });
});

describe('primeiro acesso por convite', function (): void {
    beforeEach(function (): void {
        $this->user = User::factory()->create([
            'clinic_id' => $this->clinic->id,
            'email' => 'convidado@luxclin.app.br',
            'email_verified_at' => null,
        ]);
    });

    it('registra o convite com origem invite e first_access verdadeiro', function (): void {
        $token = Password::broker('invites')->createToken($this->user);

        test()->postJson('/api/v1/auth/set-password', [
            'token' => $token,
            'email' => 'convidado@luxclin.app.br',
            'password' => PASSWORD_TRAIL_NEW,
            'password_confirmation' => PASSWORD_TRAIL_NEW,
        ])->assertOk();

        $entry = passwordTrailEntries()->sole();

        expect($entry->properties['origin'])->toBe('invite')
            ->and($entry->properties['first_access'])->toBeTrue()
            ->and($entry->subject_id)->toBe($this->user->id)
            ->and($entry->causer_id)->toBe($this->user->id);
    });

    it('mantém a senha gravada quando a trilha falha no convite', function (): void {
        $token = Password::broker('invites')->createToken($this->user);
        app()->instance(LoginAuditLogRepositoryInterface::class, new FailingLoginAuditLogRepository);

        test()->postJson('/api/v1/auth/set-password', [
            'token' => $token,
            'email' => 'convidado@luxclin.app.br',
            'password' => PASSWORD_TRAIL_NEW,
            'password_confirmation' => PASSWORD_TRAIL_NEW,
        ])->assertOk();

        expect(Hash::check(PASSWORD_TRAIL_NEW, (string) $this->user->fresh()->password))->toBeTrue();
    });
});

describe('primeira senha do cadastro da clínica', function (): void {
    beforeEach(function (): void {
        $this->clinic->forceFill([
            'onboarding_step' => OnboardingStep::SettingPassword,
            'onboarding_completed_at' => null,
        ])->save();

        $this->owner = User::factory()->unverified()->create([
            'clinic_id' => $this->clinic->id,
        ]);
        $this->owner->assignRole('owner');
    });

    it('registra o cadastro da clínica com origem onboarding e first_access verdadeiro', function (): void {
        app(ClinicOnboardingService::class)->setPassword($this->owner, PASSWORD_TRAIL_NEW);

        $entry = passwordTrailEntries()->sole();

        expect($entry->properties['origin'])->toBe('onboarding')
            ->and($entry->properties['first_access'])->toBeTrue()
            ->and($entry->subject_id)->toBe($this->owner->id)
            ->and($entry->causer_id)->toBe($this->owner->id);
    });

    it('conclui o passo da senha do cadastro mesmo quando a trilha falha', function (): void {
        app()->instance(LoginAuditLogRepositoryInterface::class, new FailingLoginAuditLogRepository);

        $clinic = app(ClinicOnboardingService::class)->setPassword($this->owner, PASSWORD_TRAIL_NEW);

        expect($clinic->onboarding_step)->toBe(OnboardingStep::ProfileSetup)
            ->and(Hash::check(PASSWORD_TRAIL_NEW, (string) $this->owner->fresh()->password))->toBeTrue();
    });
});

describe('registro no portal', function (): void {
    it('registra a criação de conta nova no portal com origem portal_register e first_access verdadeiro', function (): void {
        test()->postJson('/api/v1/portal/register', [
            'name' => 'Paciente Novo',
            'email' => 'paciente.novo@email.com',
            'password' => PASSWORD_TRAIL_NEW,
            'password_confirmation' => PASSWORD_TRAIL_NEW,
            'cpf' => '529.982.247-25',
            'clinic_id' => $this->clinic->id,
        ])->assertCreated();

        $user = User::where('email', 'paciente.novo@email.com')->sole();
        $entry = passwordTrailEntries()->sole();

        expect($entry->properties['origin'])->toBe('portal_register')
            ->and($entry->properties['first_access'])->toBeTrue()
            ->and($entry->subject_id)->toBe($user->id)
            ->and($entry->causer_id)->toBe($user->id);
    });

    it('registra a reivindicação de ficha existente no portal com origem portal_register e first_access verdadeiro', function (): void {
        $existing = User::factory()->create([
            'cpf' => '98765432100',
            'clinic_id' => $this->clinic->id,
            'email' => null,
            'password' => null,
            'is_active' => true,
        ]);

        test()->postJson('/api/v1/portal/register', [
            'name' => $existing->name,
            'email' => 'ficha.reivindicada@email.com',
            'password' => PASSWORD_TRAIL_NEW,
            'password_confirmation' => PASSWORD_TRAIL_NEW,
            'cpf' => '987.654.321-00',
            'clinic_id' => $this->clinic->id,
        ])->assertCreated();

        $entry = passwordTrailEntries()->sole();

        expect($entry->properties['origin'])->toBe('portal_register')
            ->and($entry->properties['first_access'])->toBeTrue()
            ->and($entry->subject_id)->toBe($existing->id)
            ->and($entry->causer_id)->toBe($existing->id);
    });
});

it('não guarda a senha nem o resumo dela em nenhuma entrada da trilha de senha', function (): void {
    $user = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => 'carla@clinica.com',
        'password' => PASSWORD_TRAIL_OLD,
        'is_active' => true,
    ]);

    app('auth')->forgetGuards();
    $sessao = test()->postJson('/api/v1/auth/login', [
        'email' => 'carla@clinica.com',
        'password' => PASSWORD_TRAIL_OLD,
    ])->assertOk()->json('data.access_token');

    app('auth')->forgetGuards();
    test()->withToken($sessao)->postJson('/api/v1/auth/change-password', [
        'current_password' => PASSWORD_TRAIL_OLD,
        'password' => PASSWORD_TRAIL_NEW,
        'password_confirmation' => PASSWORD_TRAIL_NEW,
    ])->assertOk();

    $hash = (string) $user->fresh()->password;

    $entry = passwordTrailEntries()->sole();
    $serialized = mb_strtolower((string) $entry->properties->toJson());

    expect($serialized)->not->toContain(mb_strtolower(PASSWORD_TRAIL_OLD))
        ->and($serialized)->not->toContain(mb_strtolower(PASSWORD_TRAIL_NEW))
        ->and($serialized)->not->toContain(mb_strtolower($hash));
});
