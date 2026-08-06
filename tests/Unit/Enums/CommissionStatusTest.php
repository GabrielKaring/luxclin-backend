<?php

declare(strict_types=1);

use App\Enums\CommissionStatus;

describe('CommissionStatus — valores persistidos', function (): void {
    it('expõe exatamente os valores aceitos pela coluna status', function (): void {
        expect(array_column(CommissionStatus::cases(), 'value'))->toBe(['open', 'paid']);
    });

    it('recusa valor fora do conjunto fechado', function (string $raw): void {
        expect(CommissionStatus::tryFrom($raw))->toBeNull();
    })->with(['OPEN', 'closed', 'pending', '']);

    it('reconstrói o case a partir da string gravada na coluna', function (string $raw, CommissionStatus $expected): void {
        expect(CommissionStatus::from($raw))->toBe($expected);
    })->with([
        'aberta' => ['open', CommissionStatus::Open],
        'paga' => ['paid', CommissionStatus::Paid],
    ]);
});
