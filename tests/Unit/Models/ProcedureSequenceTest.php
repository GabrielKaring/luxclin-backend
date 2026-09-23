<?php

declare(strict_types=1);

use App\Enums\AgeBand;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\ProcedureSequence;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();
    $this->procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
});

describe('ProcedureSequence — unicidade do agregado', function (): void {
    it('recusa uma segunda linha geral para a mesma clínica, data e procedimento', function (): void {
        ProcedureSequence::factory()->create([
            'clinic_id' => $this->clinic->id,
            'procedure_id' => $this->procedure->id,
            'feature_date' => '2026-06-01',
            'age_band' => null,
        ]);

        expect(fn () => ProcedureSequence::factory()->create([
            'clinic_id' => $this->clinic->id,
            'procedure_id' => $this->procedure->id,
            'feature_date' => '2026-06-01',
            'age_band' => null,
        ]))->toThrow(QueryException::class);
    });

    it('recusa uma segunda linha na mesma faixa para a mesma clínica, data e procedimento', function (): void {
        ProcedureSequence::factory()->create([
            'clinic_id' => $this->clinic->id,
            'procedure_id' => $this->procedure->id,
            'feature_date' => '2026-06-01',
            'age_band' => AgeBand::From25To34->value,
        ]);

        expect(fn () => ProcedureSequence::factory()->create([
            'clinic_id' => $this->clinic->id,
            'procedure_id' => $this->procedure->id,
            'feature_date' => '2026-06-01',
            'age_band' => AgeBand::From25To34->value,
        ]))->toThrow(QueryException::class);
    });

    it('permite o agregado geral e faixas distintas coexistirem para o mesmo procedimento na mesma data', function (): void {
        ProcedureSequence::factory()->create([
            'clinic_id' => $this->clinic->id,
            'procedure_id' => $this->procedure->id,
            'feature_date' => '2026-06-01',
            'age_band' => null,
        ]);

        ProcedureSequence::factory()->create([
            'clinic_id' => $this->clinic->id,
            'procedure_id' => $this->procedure->id,
            'feature_date' => '2026-06-01',
            'age_band' => AgeBand::From25To34->value,
        ]);

        ProcedureSequence::factory()->create([
            'clinic_id' => $this->clinic->id,
            'procedure_id' => $this->procedure->id,
            'feature_date' => '2026-06-01',
            'age_band' => AgeBand::From35To44->value,
        ]);

        expect(ProcedureSequence::query()->count())->toBe(3);
    });
});

describe('ProcedureSequence — casts', function (): void {
    it('devolve age_band como enum quando preenchida e null quando ausente', function (): void {
        $withBand = ProcedureSequence::factory()->create([
            'clinic_id' => $this->clinic->id,
            'procedure_id' => $this->procedure->id,
            'age_band' => AgeBand::From45To54->value,
        ]);

        $general = ProcedureSequence::factory()->create([
            'clinic_id' => $this->clinic->id,
            'procedure_id' => Procedure::factory()->create(['clinic_id' => $this->clinic->id])->id,
            'age_band' => null,
        ]);

        expect($withBand->fresh()->age_band)->toBe(AgeBand::From45To54)
            ->and($general->fresh()->age_band)->toBeNull();
    });

    it('faz o round-trip de next_procedures como array associativo', function (): void {
        $transitions = [
            ['procedure_id' => 'p1', 'count' => 3, 'median_days' => 45.0],
            ['procedure_id' => 'p2', 'count' => 1, 'median_days' => 90.0],
        ];

        $sequence = ProcedureSequence::factory()->create([
            'clinic_id' => $this->clinic->id,
            'procedure_id' => $this->procedure->id,
            'next_procedures' => $transitions,
        ]);

        expect($sequence->fresh()->next_procedures)->toEqual($transitions);
    });
});

describe('ProcedureSequence — isolamento de tenant', function (): void {
    it('nunca devolve linha de outra clínica para usuário autenticado', function (): void {
        $otherClinic = Clinic::factory()->create();

        ProcedureSequence::factory()->create([
            'clinic_id' => $otherClinic->id,
            'procedure_id' => Procedure::factory()->create(['clinic_id' => $otherClinic->id])->id,
        ]);

        ProcedureSequence::factory()->create([
            'clinic_id' => $this->clinic->id,
            'procedure_id' => $this->procedure->id,
        ]);

        Passport::actingAs(User::factory()->create(['clinic_id' => $this->clinic->id]));

        $visible = ProcedureSequence::query()->get();

        expect($visible)->toHaveCount(1)
            ->and($visible->first()->clinic_id)->toBe($this->clinic->id);
    });
});

describe('ProcedureSequence — factory', function (): void {
    it('cria o procedimento padrão na mesma clínica da sequência', function (): void {
        $sequence = ProcedureSequence::factory()->create([
            'clinic_id' => $this->clinic->id,
        ]);

        expect($sequence->procedure->clinic_id)->toBe($this->clinic->id);
    });
});

describe('ProcedureSequence — cascade', function (): void {
    it('apaga as linhas da clínica quando ela é definitivamente excluída', function (): void {
        ProcedureSequence::factory()->create([
            'clinic_id' => $this->clinic->id,
            'procedure_id' => $this->procedure->id,
        ]);

        $this->clinic->forceDelete();

        expect(ProcedureSequence::query()->withoutGlobalScopes()->count())->toBe(0);
    });

    it('apaga as linhas do procedimento quando ele é definitivamente excluído', function (): void {
        ProcedureSequence::factory()->create([
            'clinic_id' => $this->clinic->id,
            'procedure_id' => $this->procedure->id,
        ]);

        $this->procedure->forceDelete();

        expect(ProcedureSequence::query()->withoutGlobalScopes()->count())->toBe(0);
    });
});
