<?php

declare(strict_types=1);

use App\Enums\OnboardingStep;
use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

const LIMIT_KEY_FORGOT_URL = '/api/v1/auth/forgot-password';

const LIMIT_KEY_RESEND_URL = '/api/v1/onboarding/resend';

/**
 * Cada solicitação sai de um IP próprio: é o teto por e-mail alvo que está sob
 * teste, e o teto por IP barraria antes dele.
 */
function limitKeyPost(string $url, string $email, int $ipSuffix): TestResponse
{
    return test()
        ->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$ipSuffix}"])
        ->postJson($url, ['email' => $email]);
}

beforeEach(function (): void {
    Notification::fake();
    PassportProxyClient::configure();

    $this->clinic = Clinic::factory()->create([
        'onboarding_step' => OnboardingStep::SettingPassword,
        'onboarding_completed_at' => null,
    ]);

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $owner = User::factory()->unverified()->create([
        'clinic_id' => $this->clinic->id,
        'email' => 'ana@clinica.com',
    ]);
    $owner->assignRole('owner');
});

// ─── Teto por e-mail alvo na solicitação de redefinição ──────────────────────

it('gasta o teto de redefinição do mesmo alvo trocando a caixa do e-mail', function (): void {
    $variacoes = ['ana@clinica.com', 'ANA@clinica.com', 'Ana@Clinica.COM'];

    foreach (range(0, 9) as $i) {
        limitKeyPost(LIMIT_KEY_FORGOT_URL, $variacoes[$i % 3], $i + 1)->assertOk();
    }

    limitKeyPost(LIMIT_KEY_FORGOT_URL, 'AnA@ClInIcA.CoM', 20)
        ->assertStatus(429)
        ->assertJsonPath('code', 'TOO_MANY_REQUESTS');

    limitKeyPost(LIMIT_KEY_FORGOT_URL, 'ana@clinica.com', 21)->assertStatus(429);
});

it('não gasta o teto de redefinição de um alvo com a caixa alternada de outro', function (): void {
    foreach (range(0, 9) as $i) {
        limitKeyPost(LIMIT_KEY_FORGOT_URL, $i % 2 === 0 ? 'ana@clinica.com' : 'ANA@CLINICA.COM', $i + 1)
            ->assertOk();
    }

    limitKeyPost(LIMIT_KEY_FORGOT_URL, 'Bruno@Clinica.com', 20)->assertOk();
});

// ─── Teto por e-mail alvo no reenvio do convite de onboarding ────────────────

it('gasta o teto de reenvio do mesmo alvo trocando a caixa do e-mail', function (): void {
    limitKeyPost(LIMIT_KEY_RESEND_URL, 'ana@clinica.com', 1)->assertOk();
    limitKeyPost(LIMIT_KEY_RESEND_URL, 'ANA@clinica.com', 2)->assertOk();
    limitKeyPost(LIMIT_KEY_RESEND_URL, 'Ana@Clinica.COM', 3)->assertOk();

    limitKeyPost(LIMIT_KEY_RESEND_URL, 'AnA@ClInIcA.CoM', 4)
        ->assertStatus(429)
        ->assertJsonPath('code', 'TOO_MANY_REQUESTS');

    limitKeyPost(LIMIT_KEY_RESEND_URL, 'ana@clinica.com', 5)->assertStatus(429);
});

it('não gasta o teto de reenvio de um alvo com a caixa alternada de outro', function (): void {
    limitKeyPost(LIMIT_KEY_RESEND_URL, 'ana@clinica.com', 1)->assertOk();
    limitKeyPost(LIMIT_KEY_RESEND_URL, 'ANA@clinica.com', 2)->assertOk();
    limitKeyPost(LIMIT_KEY_RESEND_URL, 'Ana@Clinica.COM', 3)->assertOk();

    limitKeyPost(LIMIT_KEY_RESEND_URL, 'Bruno@Clinica.com', 4)->assertOk();
});
