<?php

declare(strict_types=1);

use App\Enums\FeatureName;

describe('FeatureName — catálogo de nome fixo', function (): void {
    it('declara janela de 365 dias exatamente para as features cujo nome termina em _365d, e null para as demais', function (): void {
        foreach (FeatureName::cases() as $case) {
            $endsWith365d = str_ends_with($case->value, '_365d');

            expect($case->windowDays())->toBe($endsWith365d ? 365 : null);
        }
    });

    it('cobra completude exatamente das cinco features com valor para todo cliente', function (): void {
        expect(array_map(fn (FeatureName $feature): string => $feature->value, FeatureName::alwaysFilled()))
            ->toBe([
                'appointments_count_lifetime',
                'appointments_count_365d',
                'completed_appointments_count_lifetime',
                'revenue_365d',
                'distinct_procedures_lifetime',
            ]);
    });
});
