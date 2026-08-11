<?php

declare(strict_types=1);

use App\Enums\CommissionType;
use App\Models\Clinic;
use App\Models\Commission;
use App\Models\User;
use App\Services\Financial\CommissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

describe('CommissionService::calculate', function (): void {
    beforeEach(function (): void {
        $this->service = app(CommissionService::class);
    });

    it('calcula comissão por percentual corretamente', function (): void {
        $amount = $this->service->calculate(CommissionType::Percentage, 10, 100.00);
        expect($amount)->toBe(10.0);
    });

    it('calcula comissão percentual com valores de borda (percentual zero)', function (): void {
        $amount = $this->service->calculate(CommissionType::Percentage, 0, 100.00);
        expect($amount)->toBe(0.0);
    });

    it('calcula comissão percentual com procedimento sem valor de comissão configurada', function (): void {
        $amount = $this->service->calculate(CommissionType::Percentage, 0, 250.00);
        expect($amount)->toBe(0.0);
    });

    it('calcula comissão por valor fixo', function (): void {
        $amount = $this->service->calculate(CommissionType::Fixed, 50.00, 300.00);
        expect($amount)->toBe(50.0);
    });

    it('calcula comissão fixo com comissão zero', function (): void {
        $amount = $this->service->calculate(CommissionType::Fixed, 0, 100.00);
        expect($amount)->toBe(0.0);
    });

    it('arredonda resultado para 2 casas decimais', function (): void {
        $amount = $this->service->calculate(CommissionType::Percentage, 33.333, 100.00);
        expect($amount)->toBe(33.33);
    });

    it('calcula percentual com preço fracionado', function (): void {
        $amount = $this->service->calculate(CommissionType::Percentage, 10, 150.50);
        expect($amount)->toBe(15.05);
    });
});

describe('CommissionService::getSummary', function (): void {
    beforeEach(function (): void {
        $this->service = app(CommissionService::class);
        $this->clinic = Clinic::factory()->create();
        $this->professional = User::factory()->create(['clinic_id' => $this->clinic->id]);
    });

    afterEach(function (): void {
        Carbon::setTestNow();
    });

    it('assume o mês corrente quando o período não é informado', function (): void {
        Carbon::setTestNow('2026-05-15 10:00:00');

        $summary = $this->service->getSummary($this->clinic->id);

        expect($summary['period'])->toBe('2026-05');
    });

    it('assume o mês corrente quando o período chega nulo', function (): void {
        Carbon::setTestNow('2026-11-01 00:00:00');

        $summary = $this->service->getSummary($this->clinic->id, null);

        expect($summary['period'])->toBe('2026-11');
    });

    it('assume o mês corrente sem virar de mês no último dia', function (): void {
        Carbon::setTestNow('2026-01-31 23:59:59');

        $summary = $this->service->getSummary($this->clinic->id);

        expect($summary['period'])->toBe('2026-01');
    });

    it('resume apenas o período informado', function (): void {
        Commission::factory()->create([
            'clinic_id' => $this->clinic->id,
            'professional_id' => $this->professional->id,
            'period' => '2026-03',
            'price' => 800.00,
            'amount' => 120.00,
        ]);

        Commission::factory()->create([
            'clinic_id' => $this->clinic->id,
            'professional_id' => $this->professional->id,
            'period' => '2026-04',
            'price' => 999.00,
            'amount' => 99.00,
        ]);

        expect($this->service->getSummary($this->clinic->id, '2026-03'))->toBe([
            'period' => '2026-03',
            'gross_revenue' => 800.0,
            'total_commissions' => 120.0,
            'net_profit' => 680.0,
            'uses_commission' => true,
        ]);
    });

    it('devolve totais zerados para período sem comissões', function (): void {
        expect($this->service->getSummary($this->clinic->id, '2019-02'))->toBe([
            'period' => '2019-02',
            'gross_revenue' => 0.0,
            'total_commissions' => 0.0,
            'net_profit' => 0.0,
            'uses_commission' => true,
        ]);
    });

    it('não soma comissão de outra clínica', function (): void {
        $otherClinic = Clinic::factory()->create();

        Commission::factory()->create([
            'clinic_id' => $otherClinic->id,
            'professional_id' => User::factory()->create(['clinic_id' => $otherClinic->id])->id,
            'period' => '2026-03',
            'price' => 5000.00,
            'amount' => 500.00,
        ]);

        expect($this->service->getSummary($this->clinic->id, '2026-03')['gross_revenue'])->toBe(0.0);
    });
});
