<?php

declare(strict_types=1);

use App\Enums\CommissionType;

describe('CommissionType — valores persistidos', function (): void {
    it('expõe exatamente os valores aceitos pela coluna commission_type', function (): void {
        expect(array_column(CommissionType::cases(), 'value'))->toBe(['percentage', 'fixed']);
    });

    it('recusa valor fora do conjunto fechado', function (mixed $raw): void {
        expect(CommissionType::tryFrom($raw))->toBeNull();
    })->with([
        'maiúsculo' => 'PERCENTAGE',
        'com espaço' => ' percentage',
        'inexistente' => 'hybrid',
        'vazio' => '',
    ]);
});

describe('CommissionType::applyTo — percentual', function (): void {
    it('aplica o percentual sobre o preço praticado', function (): void {
        expect(CommissionType::Percentage->applyTo(10, 200.00))->toBe(20.0);
    });

    it('devolve o preço inteiro quando o percentual é 100', function (): void {
        expect(CommissionType::Percentage->applyTo(100, 150.00))->toBe(150.0);
    });

    it('devolve zero quando o percentual configurado é zero', function (): void {
        expect(CommissionType::Percentage->applyTo(0, 250.00))->toBe(0.0);
    });

    it('devolve zero quando o preço praticado é zero', function (): void {
        expect(CommissionType::Percentage->applyTo(20, 0.0))->toBe(0.0);
    });

    it('arredonda o percentual fracionário para 2 casas', function (): void {
        expect(CommissionType::Percentage->applyTo(8.5, 150.50))->toBe(12.79);
    });

    it('arredonda para 2 casas quando o percentual gera dízima', function (): void {
        expect(CommissionType::Percentage->applyTo(33.333, 100.00))->toBe(33.33);
    });

    it('acompanha o preço: o mesmo percentual rende mais sobre preço maior', function (): void {
        expect(CommissionType::Percentage->applyTo(10, 100.00))->toBe(10.0)
            ->and(CommissionType::Percentage->applyTo(10, 300.00))->toBe(30.0);
    });
});

describe('CommissionType::applyTo — valor fixo', function (): void {
    it('devolve o valor configurado', function (): void {
        expect(CommissionType::Fixed->applyTo(50.00, 300.00))->toBe(50.0);
    });

    it('ignora o preço praticado', function (): void {
        expect(CommissionType::Fixed->applyTo(45.50, 300.00))
            ->toBe(CommissionType::Fixed->applyTo(45.50, 900.00));
    });

    it('devolve zero quando o valor fixo configurado é zero', function (): void {
        expect(CommissionType::Fixed->applyTo(0, 100.00))->toBe(0.0);
    });

    it('arredonda o valor fixo para 2 casas', function (): void {
        expect(CommissionType::Fixed->applyTo(33.333, 100.00))->toBe(33.33);
    });
});
