<?php

declare(strict_types=1);

use App\Enums\BillingInterval;
use App\Enums\ClinicAccessStatus;
use App\Enums\PlanCode;
use App\Enums\SubscriptionSource;
use App\Enums\SubscriptionStatus;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Notifications\ClinicOnboardingNotification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Spatie\Activitylog\Models\Activity;

uses(RefreshDatabase::class);

const TRIAL_CNPJ = '11222333000181';
const TRIAL_FROZEN_NOW = '2026-01-20 10:00:00';
const TRIAL_MANUAL_GRANT = ['--plan' => 'profissional', '--indefinite' => true];

beforeEach(function (): void {
    Notification::fake();
    $this->travelTo(Carbon::parse(TRIAL_FROZEN_NOW, 'UTC'));
});

function provisionTrialClinic(array $options = []): void
{
    test()->artisan('clinic:provision', array_merge([
        'name' => 'Clínica Bem Estar',
        'document' => TRIAL_CNPJ,
        'owner-name' => 'Ana Dona',
        'owner-email' => 'ana@clinica.com',
    ], $options))->assertSuccessful();
}

function trialLog(): Collection
{
    return Activity::query()->where('log_name', 'trial')->orderBy('id')->get();
}

describe('provisionamento', function (): void {
    it('provisiona em teste gratuito de 14 dias e registra o início na trilha sem dados pessoais', function (): void {
        provisionTrialClinic(['--trial' => true]);

        $clinic = Clinic::query()->where('document', TRIAL_CNPJ)->firstOrFail();

        expect($clinic->access_status)->toBe(ClinicAccessStatus::Trial)
            ->and($clinic->trial_ends_at->equalTo(Carbon::parse('2026-02-03 10:00:00', 'UTC')))->toBeTrue();

        $log = trialLog();
        expect($log)->toHaveCount(1)
            ->and($log[0]->description)->toBe('started')
            ->and($log[0]->subject_id)->toBe($clinic->id)
            ->and($log[0]->properties['old'])->toBe('active')
            ->and($log[0]->properties['new'])->toBe('trial');

        $properties = json_encode($log[0]->properties, JSON_UNESCAPED_UNICODE);
        foreach (['Clínica Bem Estar', TRIAL_CNPJ, 'Ana Dona', 'ana@clinica.com'] as $personalData) {
            expect($properties)->not->toContain($personalData);
        }
    });

    it('provisiona como ativa, sem data de fim de teste e com a assinatura manual pedida, quando não pede teste gratuito', function (): void {
        provisionTrialClinic(['--plan' => 'premium', '--interval' => 'annual', '--until' => '2026-03-31']);

        $clinic = Clinic::query()->where('document', TRIAL_CNPJ)->firstOrFail();
        $subscription = ClinicSubscription::query()->where('clinic_id', $clinic->id)->sole();

        expect($clinic->access_status)->toBe(ClinicAccessStatus::Active)
            ->and($clinic->trial_ends_at)->toBeNull()
            ->and(trialLog())->toBeEmpty()
            ->and($subscription->plan)->toBe(PlanCode::Premium)
            ->and($subscription->source)->toBe(SubscriptionSource::Manual)
            ->and($subscription->status)->toBe(SubscriptionStatus::Active)
            ->and($subscription->interval)->toBe(BillingInterval::Annual)
            ->and($subscription->current_period_end)->not->toBeNull();
    });
});

describe('conversão', function (): void {
    it('converte a clínica para ativa, limpa o aviso de eliminação e registra a conversão', function (string $state, string $document): void {
        $clinic = Clinic::factory()->{$state}()->create([
            'document' => TRIAL_CNPJ,
            'trial_deletion_warned_at' => now()->subDay(),
        ]);

        $this->artisan('clinic:convert-trial', ['document' => $document, ...TRIAL_MANUAL_GRANT])->assertSuccessful();

        $clinic->refresh();
        $subscription = ClinicSubscription::query()->where('clinic_id', $clinic->id)->sole();
        expect($clinic->access_status)->toBe(ClinicAccessStatus::Active)
            ->and($clinic->trial_deletion_warned_at)->toBeNull()
            ->and($subscription->plan)->toBe(PlanCode::Profissional)
            ->and($subscription->source)->toBe(SubscriptionSource::Manual)
            ->and($subscription->current_period_end)->toBeNull();

        $log = trialLog();
        expect($log)->toHaveCount(1)
            ->and($log[0]->description)->toBe('converted')
            ->and($log[0]->subject_id)->toBe($clinic->id)
            ->and($log[0]->properties['new'])->toBe('active');
    })->with([
        'em teste, CNPJ sem máscara' => ['trial', TRIAL_CNPJ],
        'teste vencido, CNPJ com máscara' => ['trialExpired', '11.222.333/0001-81'],
    ]);

    it('recusa a conversão com mensagem em português sem alterar nada', function (string $document, string $message, array $grant): void {
        $active = Clinic::factory()->create(['document' => TRIAL_CNPJ]);
        $trial = Clinic::factory()->trial()->create([
            'document' => '11444777000161',
            'trial_deletion_warned_at' => now()->subDay(),
        ]);
        $trialBefore = $trial->fresh()->only(['access_status', 'trial_ends_at', 'trial_deletion_warned_at']);

        $this->artisan('clinic:convert-trial', ['document' => $document, ...$grant])
            ->expectsOutputToContain($message)
            ->assertFailed();

        expect($active->fresh()->access_status)->toBe(ClinicAccessStatus::Active)
            ->and($trial->fresh()->only(['access_status', 'trial_ends_at', 'trial_deletion_warned_at']))->toEqual($trialBefore)
            ->and(trialLog())->toBeEmpty()
            ->and(ClinicSubscription::query()->count())->toBe(0);
    })->with([
        'clínica já ativa' => [TRIAL_CNPJ, 'já está ativa', TRIAL_MANUAL_GRANT],
        'CNPJ sem clínica' => ['11.555.888/0001-07', 'Nenhuma clínica cadastrada', TRIAL_MANUAL_GRANT],
        'entrada que não é CNPJ' => ['abc', 'Nenhuma clínica cadastrada', TRIAL_MANUAL_GRANT],
        'clínica em teste sem o plano' => ['11444777000161', '--plan', ['--indefinite' => true]],
        'clínica em teste com prazo que já passou' => ['11444777000161', '2026-01-19', ['--plan' => 'profissional', '--until' => '2026-01-19']],
    ]);
});

describe('reenvio do convite', function (): void {
    it('recusa pedir teste gratuito junto com o reenvio, sem reenviar nem mudar o acesso', function (): void {
        provisionTrialClinic(TRIAL_MANUAL_GRANT);

        $this->artisan('clinic:provision', ['--resend' => TRIAL_CNPJ, '--trial' => true])
            ->expectsOutputToContain('não vale com --resend')
            ->assertFailed();

        $clinic = Clinic::query()->where('document', TRIAL_CNPJ)->firstOrFail();
        expect($clinic->access_status)->toBe(ClinicAccessStatus::Active)
            ->and($clinic->trial_ends_at)->toBeNull();
        Notification::assertSentTimes(ClinicOnboardingNotification::class, 1);
    });

    it('mostra a clínica convertida como ativa, sem a data de fim do teste antigo', function (): void {
        provisionTrialClinic(['--trial' => true]);
        $this->artisan('clinic:convert-trial', ['document' => TRIAL_CNPJ, ...TRIAL_MANUAL_GRANT])->assertSuccessful();

        $exitCode = $this->withoutMockingConsoleOutput()->artisan('clinic:provision', ['--resend' => TRIAL_CNPJ]);

        expect($exitCode)->toBe(0)
            ->and(Artisan::output())->toMatch('/^\s*Acesso \.+ active\s*$/m');
    });
});
