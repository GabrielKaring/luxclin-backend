<?php

declare(strict_types=1);

use App\Enums\FeatureName;
use App\Support\ProcedureFeatureKey;

describe('ProcedureFeatureKey — chaves esparsas por procedimento', function (): void {
    it('monta a chave de contagem e a de recência a partir do identificador do procedimento', function (): void {
        expect(ProcedureFeatureKey::count('abc-123'))->toBe('procedure_abc-123_count_lifetime')
            ->and(ProcedureFeatureKey::daysSinceLast('abc-123'))->toBe('procedure_abc-123_days_since_last');
    });

    it('recusa identificador vazio ou só espaços', function (string $procedureId): void {
        expect(fn () => ProcedureFeatureKey::count($procedureId))->toThrow(InvalidArgumentException::class);
        expect(fn () => ProcedureFeatureKey::daysSinceLast($procedureId))->toThrow(InvalidArgumentException::class);
    })->with([
        'vazio' => [''],
        'só espaços' => ['   '],
    ]);

    it('não gera chave que colida com nenhum value do catálogo de nome fixo', function (): void {
        $procedureId = 'distinct_procedures_lifetime';

        expect(FeatureName::values())
            ->not->toContain(ProcedureFeatureKey::count($procedureId))
            ->not->toContain(ProcedureFeatureKey::daysSinceLast($procedureId));
    });
});
