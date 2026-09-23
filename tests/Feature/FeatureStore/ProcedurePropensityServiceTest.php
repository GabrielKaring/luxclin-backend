<?php

declare(strict_types=1);

use App\Enums\AgeBand;
use App\Enums\FeatureName;
use App\Models\Clinic;
use App\Models\FeatureSnapshot;
use App\Models\Procedure;
use App\Services\Ml\ProcedurePropensityService;
use App\Support\ProcedureFeatureKey;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->service = app(ProcedurePropensityService::class);
    $this->clinic = Clinic::factory()->create();
    $this->band = AgeBand::From25To34;
    $this->featureDate = CarbonImmutable::parse('2026-06-01');
});

function snapshotForBand(Clinic $clinic, AgeBand $band, CarbonImmutable $date, array $procedureCounts): void
{
    FeatureSnapshot::factory()->for($clinic)->on($date)->create([
        'feature_values' => array_merge(
            [FeatureName::AgeBandYears->value => $band->value],
            collect($procedureCounts)
                ->mapWithKeys(fn (int $count, string $procedureId): array => [ProcedureFeatureKey::count($procedureId) => $count])
                ->all(),
        ),
    ]);
}

it('calcula o share de cada item como a fração da coorte que realizou o procedimento', function (): void {
    $botox = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Botox']);
    $peeling = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Peeling']);

    snapshotForBand($this->clinic, $this->band, $this->featureDate, [$botox->id => 1, $peeling->id => 1]);
    snapshotForBand($this->clinic, $this->band, $this->featureDate, [$botox->id => 1]);
    snapshotForBand($this->clinic, $this->band, $this->featureDate, []);

    $result = $this->service->aggregate($this->clinic->id, $this->band, $this->featureDate);

    expect($result->sampleSize)->toBe(3);

    $shares = collect($result->procedures)->keyBy('procedureId')->map->share;

    expect($shares[$botox->id])->toBe(round(2 / 3, 4))
        ->and($shares[$peeling->id])->toBe(round(1 / 3, 4));
});

it('arredonda o share em 4 casas decimais', function (): void {
    $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);

    snapshotForBand($this->clinic, $this->band, $this->featureDate, [$procedure->id => 1]);
    snapshotForBand($this->clinic, $this->band, $this->featureDate, []);
    snapshotForBand($this->clinic, $this->band, $this->featureDate, []);

    $result = $this->service->aggregate($this->clinic->id, $this->band, $this->featureDate);

    expect($result->procedures[0]->share)->toBe(0.3333);
});

it('carrega min_age e max_age do procedimento nos três estados de restrição etária', function (?int $minAge, ?int $maxAge): void {
    $procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'min_age' => $minAge,
        'max_age' => $maxAge,
    ]);

    snapshotForBand($this->clinic, $this->band, $this->featureDate, [$procedure->id => 1]);

    $result = $this->service->aggregate($this->clinic->id, $this->band, $this->featureDate);

    expect($result->procedures[0]->minAge)->toBe($minAge)
        ->and($result->procedures[0]->maxAge)->toBe($maxAge);
})->with([
    'sem restrição declarada' => [null, null],
    'idade mínima sem teto' => [18, null],
    'faixa fechada' => [18, 35],
]);

it('exclui procedimento apagado por soft delete e mantém procedimento inativo com o mesmo share', function (): void {
    $deleted = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
    $inactive = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => false]);

    snapshotForBand($this->clinic, $this->band, $this->featureDate, [$deleted->id => 1, $inactive->id => 1]);
    snapshotForBand($this->clinic, $this->band, $this->featureDate, []);

    $deleted->delete();

    $result = $this->service->aggregate($this->clinic->id, $this->band, $this->featureDate);

    $ids = collect($result->procedures)->pluck('procedureId');

    expect($ids)->not->toContain($deleted->id)
        ->and($ids)->toContain($inactive->id);

    $inactiveItem = collect($result->procedures)->firstWhere('procedureId', $inactive->id);

    expect($inactiveItem->share)->toBe(0.5);
});

it('lança ModelNotFoundException quando a faixa pedida não tem nenhum cliente na data', function (): void {
    snapshotForBand($this->clinic, AgeBand::From45To54, $this->featureDate, []);

    $this->service->aggregate($this->clinic->id, $this->band, $this->featureDate);
})->throws(ModelNotFoundException::class);

it('lança ModelNotFoundException quando a clínica não tem snapshot na data', function (): void {
    $this->service->aggregate($this->clinic->id, $this->band, $this->featureDate);
})->throws(ModelNotFoundException::class);

it('duas chamadas iguais devolvem o mesmo corpo', function (): void {
    $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
    snapshotForBand($this->clinic, $this->band, $this->featureDate, [$procedure->id => 1]);

    $first = $this->service->aggregate($this->clinic->id, $this->band, $this->featureDate);
    $second = $this->service->aggregate($this->clinic->id, $this->band, $this->featureDate);

    expect($first)->toEqual($second);
});

it('em caso de empate no share, ordena os procedimentos alfabeticamente pelo nome do catálogo', function (): void {
    $zebra = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Zebra']);
    $alpha = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Alpha']);

    snapshotForBand($this->clinic, $this->band, $this->featureDate, [$zebra->id => 1, $alpha->id => 1]);

    $result = $this->service->aggregate($this->clinic->id, $this->band, $this->featureDate);

    expect(collect($result->procedures)->pluck('procedureName')->all())->toBe(['Alpha', 'Zebra']);
});

it('ignora chave de procedimento com identificador malformado em vez de derrubar o agregado', function (): void {
    $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);

    FeatureSnapshot::factory()->for($this->clinic)->on($this->featureDate)->create([
        'feature_values' => [
            FeatureName::AgeBandYears->value => $this->band->value,
            ProcedureFeatureKey::count($procedure->id) => 1,
            ProcedureFeatureKey::count('nao-e-um-uuid') => 1,
        ],
    ]);

    $result = $this->service->aggregate($this->clinic->id, $this->band, $this->featureDate);

    expect($result->sampleSize)->toBe(1)
        ->and(collect($result->procedures)->pluck('procedureId')->all())->toBe([$procedure->id]);
});

it('não mistura procedimento nem snapshot de outra clínica no agregado', function (): void {
    $otherClinic = Clinic::factory()->create();
    $foreignProcedure = Procedure::factory()->create(['clinic_id' => $otherClinic->id]);
    snapshotForBand($otherClinic, $this->band, $this->featureDate, [$foreignProcedure->id => 1]);

    $ownProcedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
    snapshotForBand($this->clinic, $this->band, $this->featureDate, [
        $ownProcedure->id => 1,
        $foreignProcedure->id => 1,
    ]);

    $result = $this->service->aggregate($this->clinic->id, $this->band, $this->featureDate);

    expect($result->sampleSize)->toBe(1)
        ->and(collect($result->procedures)->pluck('procedureId')->all())->toBe([$ownProcedure->id]);
});
