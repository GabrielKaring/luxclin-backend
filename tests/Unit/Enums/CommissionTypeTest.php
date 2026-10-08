<?php

declare(strict_types=1);

use App\Enums\CommissionType;

describe('CommissionType::applyTo — percentual', function (): void {
    it('aplica o percentual sobre o preço praticado', function (): void {
        expect(CommissionType::Percentage->applyTo(10, 200.00))->toBe(20.0);
    });

    it('arredonda o percentual fracionário para 2 casas', function (): void {
        expect(CommissionType::Percentage->applyTo(8.5, 150.50))->toBe(12.79);
    });
});

describe('CommissionType::applyTo — valor fixo', function (): void {
    it('devolve o valor configurado, ignorando o preço praticado', function (): void {
        expect(CommissionType::Fixed->applyTo(45.50, 300.00))->toBe(45.5)
            ->and(CommissionType::Fixed->applyTo(45.50, 900.00))->toBe(45.5);
    });

    it('arredonda o valor fixo para 2 casas', function (): void {
        expect(CommissionType::Fixed->applyTo(33.333, 100.00))->toBe(33.33);
    });
});
