<?php

declare(strict_types=1);

use App\DTOs\Ml\FeatureCompletenessData;
use App\DTOs\Ml\FeatureStoreBuildData;
use App\Models\Clinic;
use App\Services\Ml\FeatureStoreBuildService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

it('usa o dia anterior como data de referência quando --date não é informado', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-06-15 04:00:00'));
    $clinic = Clinic::factory()->create();
    Log::spy();

    $this->artisan('ml:build-features')->assertSuccessful();

    Log::shouldHaveReceived('info')
        ->withArgs(fn (string $message, array $context): bool => $context['clinic_id'] === $clinic->id
            && $context['feature_date'] === '2026-06-14');
});

it('materializa na data explícita passada em --date', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-06-15'));
    $clinic = Clinic::factory()->create();
    Log::spy();

    $this->artisan('ml:build-features', ['--date' => '2026-06-01'])->assertSuccessful();

    Log::shouldHaveReceived('info')
        ->withArgs(fn (string $message, array $context): bool => $context['clinic_id'] === $clinic->id
            && $context['feature_date'] === '2026-06-01');
});

it('recusa data futura sem materializar nenhuma clínica', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-06-15'));
    Clinic::factory()->create();
    Log::spy();

    $this->artisan('ml:build-features', ['--date' => '2026-06-16'])
        ->expectsOutputToContain('Data futura não tem histórico')
        ->assertFailed();

    Log::shouldNotHaveReceived('info');
    Log::shouldNotHaveReceived('warning');
});

it('recusa data em formato inválido, impossível ou que transbordaria para outro mês', function (string $date): void {
    $this->artisan('ml:build-features', ['--date' => $date])
        ->expectsOutputToContain('Data inválida')
        ->assertFailed();
})->with([
    'lixo' => ['xx'],
    'dia impossível' => ['2026-02-30'],
    'mês que transborda para o ano seguinte' => ['2026-13-45'],
]);

it('recusa --clinic fora do formato UUID sem consultar o banco', function (): void {
    $this->artisan('ml:build-features', ['--clinic' => 'nao-e-um-uuid'])
        ->expectsOutputToContain('nao-e-um-uuid não encontrada')
        ->assertFailed();
});

it('recusa --clinic com UUID bem formado que não existe', function (): void {
    $missingId = '11111111-1111-1111-1111-111111111111';

    $this->artisan('ml:build-features', ['--clinic' => $missingId])
        ->expectsOutputToContain("{$missingId} não encontrada")
        ->assertFailed();
});

it('aceita --clinic apontando para clínica inativa, para reprocesso manual', function (): void {
    $clinic = Clinic::factory()->create(['is_active' => false]);
    Log::spy();

    $this->artisan('ml:build-features', ['--clinic' => $clinic->id])->assertSuccessful();

    Log::shouldHaveReceived('info')
        ->withArgs(fn (string $message, array $context): bool => $context['clinic_id'] === $clinic->id);
});

it('sai com FAILURE e reporta a clínica quando a completude fica abaixo do mínimo', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-06-15'));
    $clinic = Clinic::factory()->create();

    $featureDate = CarbonImmutable::parse('2026-06-01');
    $brokenMeasure = new FeatureCompletenessData(
        measuredClients: 5,
        skippedClients: 0,
        filledValues: 1,
        totalValues: 10,
        nullsByFeature: ['ltv' => 4],
    );
    $result = new FeatureStoreBuildData($featureDate, 0.8, [$clinic->id => $brokenMeasure]);

    $mock = Mockery::mock(FeatureStoreBuildService::class);
    $mock->shouldReceive('buildForDate')->once()->andReturn($result);
    $this->app->instance(FeatureStoreBuildService::class, $mock);

    $this->artisan('ml:build-features', ['--date' => '2026-06-01'])
        ->expectsOutputToContain('Completude abaixo de 0.8 em 1 clínica(s)')
        ->expectsOutputToContain($clinic->id)
        ->assertFailed();
});

it('sem --clinic varre só as clínicas ativas, ignorando inativa e removida', function (): void {
    $active = Clinic::factory()->create(['is_active' => true]);
    $inactive = Clinic::factory()->create(['is_active' => false]);
    $removed = Clinic::factory()->create(['is_active' => true]);
    $removed->delete();
    Log::spy();

    $this->artisan('ml:build-features')->assertSuccessful();

    Log::shouldHaveReceived('info')
        ->once()
        ->withArgs(fn (string $message, array $context): bool => $context['clinic_id'] === $active->id);
});
