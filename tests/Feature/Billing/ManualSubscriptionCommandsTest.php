<?php

declare(strict_types=1);

use App\Enums\BillingInterval;
use App\Enums\PlanCode;
use App\Enums\SubscriptionSource;
use App\Enums\SubscriptionStatus;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Services\Billing\EntitlementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;

uses(RefreshDatabase::class);

const MANUAL_GRANT_CNPJ = '11222333000181';

const MANUAL_GRANT_NOW_UTC = '2026-03-10 01:00:00';

const MANUAL_GRANT_TODAY_IN_CLINIC = '2026-03-09';

beforeEach(function (): void {
    $this->travelTo(Carbon::parse(MANUAL_GRANT_NOW_UTC, 'UTC'));
    config(['billing.enforce_modules' => true]);
});

function manualGrantClinic(array $attributes = []): Clinic
{
    return Clinic::factory()->create(['document' => MANUAL_GRANT_CNPJ, 'timezone' => 'America/Sao_Paulo', ...$attributes]);
}

function manualGrantSnapshot(): array
{
    return ClinicSubscription::query()->orderBy('id')->get()
        ->map(fn (ClinicSubscription $subscription): array => $subscription->only(['id', 'plan', 'source', 'status', 'current_period_end']))
        ->all();
}

it('concede a cortesia até o fim do dia informado no fuso da clínica, encerra a manual que ela substitui e confirma a clínica pelo nome', function (): void {
    $clinic = manualGrantClinic(['name' => 'Clínica Cortesia']);
    $previous = ClinicSubscription::factory()->plan(PlanCode::Profissional)->create(['clinic_id' => $clinic->id]);

    $this->artisan('billing:grant', [
        'document' => '11.222.333/0001-81',
        '--plan' => 'premium',
        '--interval' => 'annual',
        '--until' => MANUAL_GRANT_TODAY_IN_CLINIC,
    ])->expectsOutputToContain('concedida à clínica Clínica Cortesia')->assertSuccessful();

    $current = ClinicSubscription::query()->where('clinic_id', $clinic->id)->where('status', SubscriptionStatus::Active)->sole();

    expect($previous->fresh()->status)->toBe(SubscriptionStatus::Ended)
        ->and($previous->fresh()->ended_at)->not->toBeNull()
        ->and($current->plan)->toBe(PlanCode::Premium)
        ->and($current->source)->toBe(SubscriptionSource::Manual)
        ->and($current->interval)->toBe(BillingInterval::Annual)
        ->and($current->current_period_end->greaterThanOrEqualTo(Carbon::parse('2026-03-10 02:59:59', 'UTC')))->toBeTrue()
        ->and($current->current_period_end->lessThanOrEqualTo(Carbon::parse('2026-03-10 03:00:00', 'UTC')))->toBeTrue();
});

it('recusa a concessão dizendo o motivo, sem tocar em assinatura alguma', function (Closure $makeClinic, array $options, string $reason): void {
    $makeClinic();
    $before = manualGrantSnapshot();

    $this->artisan('billing:grant', ['document' => MANUAL_GRANT_CNPJ, ...$options])
        ->expectsOutputToContain($reason)
        ->assertFailed();

    expect(manualGrantSnapshot())->toEqual($before);
})->with([
    'sem o plano' => [fn () => manualGrantClinic(), ['--until' => MANUAL_GRANT_TODAY_IN_CLINIC], '--plan'],
    'sem o prazo' => [fn () => manualGrantClinic(), ['--plan' => 'premium'], '--indefinite'],
    'com os dois prazos ao mesmo tempo' => [fn () => manualGrantClinic(), ['--plan' => 'premium', '--until' => MANUAL_GRANT_TODAY_IN_CLINIC, '--indefinite' => true], '--indefinite'],
    'com data que não existe no calendário' => [fn () => manualGrantClinic(), ['--plan' => 'premium', '--until' => '2027-02-30'], '2027-02-30'],
    'com prazo que já passou no fuso da clínica' => [fn () => manualGrantClinic(), ['--plan' => 'premium', '--until' => '2026-03-08'], '2026-03-08'],
    'para clínica em teste, apontando a conversão' => [fn () => Clinic::factory()->trial()->create(['document' => MANUAL_GRANT_CNPJ]), ['--plan' => 'premium', '--indefinite' => true], 'clinic:convert-trial'],
    'para clínica com assinatura paga ativa no gateway' => [
        fn () => ClinicSubscription::factory()->gateway()->create(['clinic_id' => manualGrantClinic()->id]),
        ['--plan' => 'premium', '--indefinite' => true],
        'gateway',
    ],
]);

it('revoga só a assinatura manual vigente, nunca a paga no gateway', function (Closure $subscribe, bool $revoked, PlanCode $planAfter): void {
    $clinic = manualGrantClinic();
    $subscription = $subscribe(ClinicSubscription::factory()->plan(PlanCode::Profissional))->create(['clinic_id' => $clinic->id]);

    $exitCode = Artisan::call('billing:revoke', ['document' => MANUAL_GRANT_CNPJ]);

    expect($exitCode === 0)->toBe($revoked)
        ->and($subscription->fresh()->status)->toBe($revoked ? SubscriptionStatus::Ended : SubscriptionStatus::Active)
        ->and(app(EntitlementService::class)->planOf($clinic->fresh())->code)->toBe($planAfter);
})->with([
    'cortesia manual: encerrada, a clínica cai no Essencial' => [fn ($factory) => $factory, true, PlanCode::Essencial],
    'assinatura do gateway: recusada, segue paga' => [fn ($factory) => $factory->gateway(), false, PlanCode::Profissional],
]);

it('liga e desliga o preço de fundadora da clínica', function (): void {
    $clinic = manualGrantClinic();

    $this->artisan('billing:founder', ['document' => MANUAL_GRANT_CNPJ, '--enable' => true])->assertSuccessful();
    $enabled = $clinic->fresh()->founder_pricing;

    $this->artisan('billing:founder', ['document' => MANUAL_GRANT_CNPJ, '--disable' => true])->assertSuccessful();

    expect($enabled)->toBeTrue()
        ->and($clinic->fresh()->founder_pricing)->toBeFalse();
});

it('lista o acesso efetivo e o plano de cada clínica, com o último dia da cortesia no fuso da clínica', function (): void {
    $courtesy = manualGrantClinic(['name' => 'Clínica Cortesia']);
    ClinicSubscription::factory()->plan(PlanCode::Profissional)->until(Carbon::parse('2026-06-30 23:59:59', 'America/Sao_Paulo'))->create(['clinic_id' => $courtesy->id]);
    Clinic::factory()->create(['name' => 'Clínica Sem Assinatura']);
    Clinic::factory()->trial()->create(['name' => 'Clínica Teste Vencido', 'trial_ends_at' => now()->subHour()]);

    Artisan::call('billing:status');
    $lines = collect(explode("\n", Artisan::output()));
    $lineOf = fn (string $clinic): string => (string) $lines->first(fn (string $line): bool => str_contains($line, $clinic));

    expect($lineOf('Clínica Cortesia'))->toContain('profissional')->toContain('manual')->toContain('2026-06-30')
        ->and($lineOf('Clínica Sem Assinatura'))->toContain('essencial')->not->toContain('manual')
        ->and($lineOf('Clínica Teste Vencido'))->toContain('trial_expired');
});
