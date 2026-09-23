<?php

declare(strict_types=1);

use App\Enums\AgeBand;
use App\Support\ProcedureSequenceTally;

describe('ProcedureSequenceTally — acumulador de sequências por bloco de clientes', function (): void {
    it('mantém a faixa do primeiro registro do escopo, ignorando registros seguintes do mesmo escopo', function (): void {
        $tally = new ProcedureSequenceTally;

        $tally->addScope('band:25', AgeBand::From25To34);
        $tally->addScope('band:25', AgeBand::From25To34);

        expect($tally->scopes())->toBe(['band:25' => AgeBand::From25To34]);
    });

    it('soma band_size e band_count entre blocos diferentes do mesmo escopo', function (): void {
        $tally = new ProcedureSequenceTally;

        $tally->addBase('general', 3, ['proc-y' => 2]);
        $tally->addBase('general', 5, ['proc-y' => 1, 'proc-z' => 4]);

        expect($tally->bandSize('general'))->toBe(8)
            ->and($tally->bandCount('general', 'proc-y'))->toBe(3)
            ->and($tally->bandCount('general', 'proc-z'))->toBe(4);
    });

    it('soma a contagem de coorte entre blocos diferentes do mesmo procedimento e escopo', function (): void {
        $tally = new ProcedureSequenceTally;

        $tally->addCohort('general', 'proc-x', 4);
        $tally->addCohort('general', 'proc-x', 6);

        expect($tally->cohorts('general'))->toBe(['proc-x' => 10]);
    });

    it('acumula no histograma pacientes de dias repetidos, no mesmo bloco e entre blocos', function (): void {
        $tally = new ProcedureSequenceTally;

        $tally->addPair('general', 'proc-x', 'proc-y', 10);
        $tally->addPair('general', 'proc-x', 'proc-y', 10);
        $tally->addPair('general', 'proc-x', 'proc-y', 20);

        expect($tally->nextDays('general', 'proc-x'))->toBe([
            'proc-y' => [10 => 2, 20 => 1],
        ]);
    });

    it('devolve 0 ou vazio para escopo, procedimento ou par nunca acumulados', function (): void {
        $tally = new ProcedureSequenceTally;

        $tally->addBase('general', 1, []);
        $tally->addCohort('general', 'proc-x', 1);

        expect($tally->bandSize('band:25'))->toBe(0)
            ->and($tally->bandCount('general', 'proc-desconhecido'))->toBe(0)
            ->and($tally->cohorts('band:25'))->toBe([])
            ->and($tally->nextDays('general', 'proc-desconhecido'))->toBe([]);
    });
});
