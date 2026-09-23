<?php

declare(strict_types=1);

use App\Repositories\Contracts\FeatureSourceRepositoryInterface;
use App\Services\Ml\ProcedureSequenceMaterializationService;
use App\Support\ProcedureSequenceTally;

function percentilesFor(array $days): array
{
    $tally = new ProcedureSequenceTally;
    $tally->addScope('general', null);
    $tally->addBase('general', count($days), []);
    $tally->addCohort('general', 'proc-x', count($days));

    foreach ($days as $day) {
        $tally->addPair('general', 'proc-x', 'proc-y', $day);
    }

    $service = new ProcedureSequenceMaterializationService(Mockery::mock(FeatureSourceRepositoryInterface::class));
    $rows = $service->rowsFrom($tally);
    $next = $rows[0]['next_procedures'][0];

    return [$next['days_p25'], $next['days_median'], $next['days_p75']];
}

describe('ProcedureSequenceMaterializationService — percentis de dias via histograma', function (): void {
    it('devolve o próprio dia para p25, mediana e p75 quando só há uma paciente', function (): void {
        expect(percentilesFor([7]))->toBe([7.0, 7.0, 7.0]);
    });

    it('interpola linearmente entre os dois valores quando há duas pacientes', function (): void {
        expect(percentilesFor([10, 30]))->toBe([15.0, 20.0, 25.0]);
    });

    it('interpola a partir do histograma quando dias se repetem, batendo com percentile_cont do Postgres', function (): void {
        expect(percentilesFor([5, 5, 5, 10]))->toBe([5.0, 5.0, 6.3]);
    });
});
