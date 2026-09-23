<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\FeatureSnapshot;
use App\Models\Procedure;
use App\Models\ProcedureSequence;
use App\Services\Ml\ProcedureSequenceQueryService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->service = app(ProcedureSequenceQueryService::class);
    $this->clinic = Clinic::factory()->create();
    $this->featureDate = CarbonImmutable::parse('2026-06-01');
    $this->procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
});

function sequenceServiceRow(Clinic $clinic, Procedure $procedure, CarbonImmutable $date): ProcedureSequence
{
    return ProcedureSequence::factory()->on($date)->forBand(null)->create([
        'clinic_id' => $clinic->id,
        'procedure_id' => $procedure->id,
    ]);
}

describe('procedimento sem sequência servível', function (): void {
    it('lança ModelNotFoundException para procedimento fora do catálogo da clínica', function (): void {
        $otherClinic = Clinic::factory()->create();
        $foreign = Procedure::factory()->create(['clinic_id' => $otherClinic->id]);
        FeatureSnapshot::factory()->for($this->clinic)->on($this->featureDate)->create();
        FeatureSnapshot::factory()->for($otherClinic)->on($this->featureDate)->create();
        sequenceServiceRow($otherClinic, $foreign, $this->featureDate);

        $this->service->forProcedure($this->clinic->id, $foreign->id);
    })->throws(ModelNotFoundException::class);

    it('lança ModelNotFoundException quando a clínica não tem snapshot', function (): void {
        sequenceServiceRow($this->clinic, $this->procedure, $this->featureDate);

        $this->service->forProcedure($this->clinic->id, $this->procedure->id);
    })->throws(ModelNotFoundException::class);

    it('lança ModelNotFoundException quando a data vigente não tem a linha do procedimento', function (): void {
        FeatureSnapshot::factory()->for($this->clinic)->on($this->featureDate)->create();
        FeatureSnapshot::factory()->for($this->clinic)->on($this->featureDate->addMonth())->create();
        sequenceServiceRow($this->clinic, $this->procedure, $this->featureDate);

        $this->service->forProcedure($this->clinic->id, $this->procedure->id);
    })->throws(ModelNotFoundException::class);
});
