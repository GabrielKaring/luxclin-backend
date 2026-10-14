<?php

declare(strict_types=1);

use App\Enums\PlanCode;
use App\Enums\SubscriptionStatus;
use App\Jobs\ProcessPortalRegistration;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Models\PortalRegistrationIntent;
use App\Models\User;
use App\Services\Auth\PortalRegistrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;

uses(RefreshDatabase::class);

const PORTAL_MODULE_REFUSAL = 'Esta clínica não está aceitando novos cadastros pelo portal.';

const PORTAL_MODULE_EMAIL = 'maria.paciente@email.com.br';

const PORTAL_MODULE_CONFIRM_TOKEN = 'Hn3kQ7pXw2Lm9Rt4Vb6Yc8Zd1Fg5Jh0Ks3Np7Qr2Tu6Wx9Ya4Bc8De1Gf5Hj0Lm';

beforeEach(function (): void {
    Carbon::setTestNow('2026-10-09 12:00:00');
    config(['billing.enforce_modules' => true]);
    Queue::fake();
    Notification::fake();
});

function portalModuleRegister(Clinic $clinic): TestResponse
{
    return test()->postJson('/api/v1/portal/register', [
        'name' => 'Maria Paciente',
        'email' => PORTAL_MODULE_EMAIL,
        'cpf' => '529.982.247-25',
        'phone' => '(48) 99999-0001',
        'clinic_id' => $clinic->id,
    ]);
}

function portalModuleBearerOfAnotherClinic(): void
{
    Passport::actingAs(User::factory()->create(['clinic_id' => Clinic::factory()->subscribed(PlanCode::Essencial)->create()->id]));
}

function portalModuleExpiredProfissional(): Clinic
{
    $clinic = Clinic::factory()->create();
    ClinicSubscription::factory()->plan(PlanCode::Profissional)->until(now()->subYear())->create(['clinic_id' => $clinic->id]);

    return $clinic;
}

it('decide o cadastro pelo portal pelo plano e pelo acesso da clínica pedida, mesmo com o bearer de outra clínica', function (Closure $makeClinic, bool $withForeignBearer, bool $enforceModules, bool $accepted): void {
    config(['billing.enforce_modules' => $enforceModules]);
    $clinic = $makeClinic();

    if ($withForeignBearer) {
        portalModuleBearerOfAnotherClinic();
    }

    $response = portalModuleRegister($clinic);

    if ($accepted) {
        $response->assertStatus(202);
        Queue::assertPushed(ProcessPortalRegistration::class, fn (ProcessPortalRegistration $job): bool => $job->clinicId === $clinic->id);
    } else {
        $response->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonPath('details.clinic_id', [PORTAL_MODULE_REFUSAL]);
        Queue::assertNothingPushed();
    }
})->with([
    'Essencial, sem sessão' => [fn (): Clinic => Clinic::factory()->subscribed(PlanCode::Essencial)->create(), false, true, false],
    'Profissional ativa, com bearer de clínica no Essencial' => [fn (): Clinic => Clinic::factory()->subscribed(PlanCode::Profissional)->create(), true, true, true],
    'Profissional vencida além da tolerância, com bearer de outra clínica e a limitação desligada' => [fn (): Clinic => portalModuleExpiredProfissional(), true, false, false],
]);

it('recusa a confirmação do cadastro na clínica sem o portal no plano, sem criar a conta', function (): void {
    $clinic = Clinic::factory()->subscribed(PlanCode::Essencial)->create();
    PortalRegistrationIntent::factory()->create([
        'clinic_id' => $clinic->id,
        'email' => PORTAL_MODULE_EMAIL,
        'cpf' => '52998224725',
        'token_hash' => hash('sha256', PORTAL_MODULE_CONFIRM_TOKEN),
    ]);

    $this->postJson('/api/v1/portal/register/confirm', [
        'token' => PORTAL_MODULE_CONFIRM_TOKEN,
        'password' => 'SenhaNova@2026',
        'password_confirmation' => 'SenhaNova@2026',
    ])->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('details.token', ['Não foi possível concluir o cadastro com este link. Faça o cadastro de novo ou procure a clínica.']);

    expect(User::query()->where('email', PORTAL_MODULE_EMAIL)->exists())->toBeFalse();
});

it('descarta o processamento sem gravar intenção nem enviar e-mail quando a clínica perdeu o portal antes de o job rodar', function (): void {
    $clinic = Clinic::factory()->subscribed(PlanCode::Profissional)->create();
    portalModuleRegister($clinic)->assertStatus(202);

    ClinicSubscription::query()->where('clinic_id', $clinic->id)->sole()
        ->update(['status' => SubscriptionStatus::Ended, 'ended_at' => now()]);

    Queue::pushed(ProcessPortalRegistration::class)->sole()->handle(app(PortalRegistrationService::class));

    expect(PortalRegistrationIntent::query()->count())->toBe(0);
    Notification::assertNothingSent();
});
