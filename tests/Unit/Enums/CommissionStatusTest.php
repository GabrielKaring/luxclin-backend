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
});

describe('CommissionStatus — regras derivadas do estado', function (): void {
    it('considera aberta apenas a comissão que ainda entra no fechamento do período', function (CommissionStatus $status, bool $isOpen): void {
        expect($status->isOpen())->toBe($isOpen);
    })->with([
        'aberta' => [CommissionStatus::Open, true],
        'paga' => [CommissionStatus::Paid, false],
    ]);
});
