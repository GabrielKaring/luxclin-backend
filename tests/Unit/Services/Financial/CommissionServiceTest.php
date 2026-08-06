<?php

declare(strict_types=1);

use App\Enums\CommissionType;
use App\Services\Financial\CommissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;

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
