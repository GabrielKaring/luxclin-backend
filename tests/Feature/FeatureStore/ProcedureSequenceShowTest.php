<?php

declare(strict_types=1);

use App\Enums\AgeBand;
use App\Models\Clinic;
use App\Models\FeatureSnapshot;
use App\Models\Procedure;
use App\Models\ProcedureSequence;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const SEQUENCE_SHOW_TOKEN = 'internal-feature-store-secret-token';

function procedureSequences(array $query = [], array $headers = [], ?string $token = SEQUENCE_SHOW_TOKEN): TestResponse
{
    $url = '/api/internal/feature-store/procedure-sequences';

    if ($query !== []) {
        $url .= '?'.http_build_query($query);
    }

    $auth = $token === null ? [] : ['Authorization' => 'Bearer '.$token];

    return test()->getJson($url, array_merge($auth, $headers));
}

function sequenceShowTransition(string $procedureId, int $patients): array
{
    return [
        'procedure_id' => $procedureId,
        'patients_count' => $patients,
        'band_count' => $patients * 2,
        'days_p25' => 10.0,
        'days_median' => 30.5,
        'days_p75' => 60.0,
    ];
}

function sequenceShowRow(Clinic $clinic, Procedure $procedure, CarbonImmutable $date, ?AgeBand $band = null, array $transitions = [], int $cohort = 5): ProcedureSequence
{
    return ProcedureSequence::factory()
        ->on($date)
        ->forBand($band)
        ->withTransitions($transitions)
        ->create([
            'clinic_id' => $clinic->id,
            'procedure_id' => $procedure->id,
            'cohort_size' => $cohort,
        ]);
}

beforeEach(function (): void {
    config(['ml.internal_token' => SEQUENCE_SHOW_TOKEN]);

    $this->clinic = Clinic::factory()->create();
    $this->featureDate = CarbonImmutable::parse('2026-06-01');
    $this->procedureX = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Peeling']);
});

it('devolve a sequência sem envelope data, com o catálogo atual de cada próximo procedimento e a ordem gravada', function (): void {
    $zeta = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Zeta', 'min_age' => 18, 'max_age' => 60]);
    $alfa = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Alfa', 'min_age' => null, 'max_age' => null]);

    FeatureSnapshot::factory()->for($this->clinic)->on($this->featureDate)->create();
    ProcedureSequence::factory()
        ->on($this->featureDate)
        ->forBand(null)
        ->withTransitions([sequenceShowTransition($zeta->id, 4), sequenceShowTransition($alfa->id, 2)])
        ->create([
            'clinic_id' => $this->clinic->id,
            'procedure_id' => $this->procedureX->id,
            'feature_version' => 'v2',
            'horizon_days' => 180,
            'cohort_size' => 7,
            'band_size' => 300,
        ]);

    $zeta->update(['min_age' => 21]);

    $response = procedureSequences(
        ['procedure_id' => $this->procedureX->id],
        ['X-Tenant-Id' => $this->clinic->id],
    )->assertOk();

    expect($response->json())->toBe([
        'tenant_id' => $this->clinic->id,
        'age_band' => null,
        'procedure_id' => $this->procedureX->id,
        'procedure_name' => 'Peeling',
        'feature_date' => '2026-06-01',
        'feature_version' => 'v2',
        'horizon_days' => 180,
        'cohort_size' => 7,
        'band_size' => 300,
        'next_procedures' => [
            [
                'procedure_id' => $zeta->id,
                'procedure_name' => 'Zeta',
                'patients_count' => 4,
                'band_count' => 8,
                'days_p25' => 10,
                'days_median' => 30.5,
                'days_p75' => 60,
                'min_age' => 21,
                'max_age' => 60,
            ],
            [
                'procedure_id' => $alfa->id,
                'procedure_name' => 'Alfa',
                'patients_count' => 2,
                'band_count' => 4,
                'days_p25' => 10,
                'days_median' => 30.5,
                'days_p75' => 60,
                'min_age' => null,
                'max_age' => null,
            ],
        ],
    ]);
});

it('lê a linha da faixa pedida e, sem faixa, a linha geral de age_band nulo', function (): void {
    FeatureSnapshot::factory()->for($this->clinic)->on($this->featureDate)->create();
    sequenceShowRow($this->clinic, $this->procedureX, $this->featureDate, null, cohort: 9);
    sequenceShowRow($this->clinic, $this->procedureX, $this->featureDate, AgeBand::From25To34, cohort: 3);

    procedureSequences(
        ['procedure_id' => $this->procedureX->id, 'age_band' => AgeBand::From25To34->label()],
        ['X-Tenant-Id' => $this->clinic->id],
    )->assertOk()
        ->assertJsonPath('age_band', AgeBand::From25To34->label())
        ->assertJsonPath('cohort_size', 3);

    procedureSequences(
        ['procedure_id' => $this->procedureX->id],
        ['X-Tenant-Id' => $this->clinic->id],
    )->assertOk()
        ->assertJsonPath('age_band', null)
        ->assertJsonPath('cohort_size', 9);
});

it('devolve 404 para a faixa sem linha na data, mesmo com a linha geral presente', function (): void {
    FeatureSnapshot::factory()->for($this->clinic)->on($this->featureDate)->create();
    sequenceShowRow($this->clinic, $this->procedureX, $this->featureDate, null);

    procedureSequences(
        ['procedure_id' => $this->procedureX->id, 'age_band' => AgeBand::From45To54->label()],
        ['X-Tenant-Id' => $this->clinic->id],
    )->assertNotFound()->assertJson(['error' => true, 'code' => 'NOT_FOUND']);
});

it('remove da lista o próximo procedimento fora do catálogo da clínica e mantém os demais', function (): void {
    $kept = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
    $removed = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
    $foreign = Procedure::factory()->create(['clinic_id' => Clinic::factory()->create()->id]);
    $removed->delete();

    FeatureSnapshot::factory()->for($this->clinic)->on($this->featureDate)->create();
    sequenceShowRow($this->clinic, $this->procedureX, $this->featureDate, null, [
        sequenceShowTransition($removed->id, 5),
        sequenceShowTransition($foreign->id, 4),
        sequenceShowTransition((string) Str::uuid(), 3),
        sequenceShowTransition($kept->id, 2),
    ]);

    $response = procedureSequences(
        ['procedure_id' => $this->procedureX->id],
        ['X-Tenant-Id' => $this->clinic->id],
    )->assertOk();

    expect($response->json('next_procedures.*.procedure_id'))->toBe([$kept->id]);
});

describe('data vigente', function (): void {
    beforeEach(function (): void {
        $this->laterDate = CarbonImmutable::parse('2026-07-01');

        FeatureSnapshot::factory()->for($this->clinic)->on($this->featureDate)->create();
        FeatureSnapshot::factory()->for($this->clinic)->on($this->laterDate)->create();
        sequenceShowRow($this->clinic, $this->procedureX, $this->featureDate, null);
    });

    it('usa a materialização anterior quando a feature_date pedida cai entre duas', function (): void {
        procedureSequences(
            ['procedure_id' => $this->procedureX->id, 'feature_date' => '2026-06-15'],
            ['X-Tenant-Id' => $this->clinic->id],
        )->assertOk()->assertJsonPath('feature_date', '2026-06-01');
    });

    it('devolve 404 quando a data vigente não tem a linha, mesmo existindo numa data anterior', function (): void {
        procedureSequences(
            ['procedure_id' => $this->procedureX->id],
            ['X-Tenant-Id' => $this->clinic->id],
        )->assertNotFound();
    });

    it('devolve 404 quando a feature_date pedida é anterior a todas as materializações', function (): void {
        procedureSequences(
            ['procedure_id' => $this->procedureX->id, 'feature_date' => '2026-05-31'],
            ['X-Tenant-Id' => $this->clinic->id],
        )->assertNotFound();
    });
});

it('devolve 404 quando a clínica não tem snapshot, mesmo com a linha de sequência gravada', function (): void {
    sequenceShowRow($this->clinic, $this->procedureX, $this->featureDate, null);

    procedureSequences(
        ['procedure_id' => $this->procedureX->id],
        ['X-Tenant-Id' => $this->clinic->id],
    )->assertNotFound();
});

it('devolve 404 para procedimento de outra clínica, mesmo com a sequência dele materializada lá', function (): void {
    $otherClinic = Clinic::factory()->create();
    $foreignProcedure = Procedure::factory()->create(['clinic_id' => $otherClinic->id]);

    FeatureSnapshot::factory()->for($this->clinic)->on($this->featureDate)->create();
    FeatureSnapshot::factory()->for($otherClinic)->on($this->featureDate)->create();
    sequenceShowRow($otherClinic, $foreignProcedure, $this->featureDate, null);

    procedureSequences(
        ['procedure_id' => $foreignProcedure->id],
        ['X-Tenant-Id' => $this->clinic->id],
    )->assertNotFound();

    procedureSequences(
        ['procedure_id' => $foreignProcedure->id],
        ['X-Tenant-Id' => $otherClinic->id],
    )->assertOk();
});

it('devolve 404 para procedimento removido do catálogo, mesmo com a sequência materializada', function (): void {
    FeatureSnapshot::factory()->for($this->clinic)->on($this->featureDate)->create();
    sequenceShowRow($this->clinic, $this->procedureX, $this->featureDate, null);
    $this->procedureX->delete();

    procedureSequences(
        ['procedure_id' => $this->procedureX->id],
        ['X-Tenant-Id' => $this->clinic->id],
    )->assertNotFound();
});

it('recusa com 401 sem token de serviço e com token errado', function (?string $token): void {
    procedureSequences(
        ['procedure_id' => $this->procedureX->id],
        ['X-Tenant-Id' => $this->clinic->id],
        $token,
    )->assertUnauthorized()->assertJson(['error' => true, 'code' => 'UNAUTHENTICATED']);
})->with([
    'sem token' => [null],
    'token errado' => ['outro-segredo'],
]);

it('devolve 422 VALIDATION_ERROR para entrada inválida', function (array $query, ?string $tenant, string $field): void {
    $headers = $tenant === null ? [] : ['X-Tenant-Id' => $tenant === 'clinic' ? $this->clinic->id : $tenant];
    $query = array_map(fn (string $value): string => $value === 'procedure' ? $this->procedureX->id : $value, $query);

    procedureSequences($query, $headers)
        ->assertUnprocessable()
        ->assertJson(['error' => true, 'code' => 'VALIDATION_ERROR'])
        ->assertJsonStructure(['details' => [$field]]);
})->with([
    'sem X-Tenant-Id' => [['procedure_id' => 'procedure'], null, 'tenant_id'],
    'X-Tenant-Id inválido' => [['procedure_id' => 'procedure'], 'nao-e-uuid', 'tenant_id'],
    'sem procedure_id' => [[], 'clinic', 'procedure_id'],
    'procedure_id inválido' => [['procedure_id' => 'abc'], 'clinic', 'procedure_id'],
    'age_band fora do enum' => [['procedure_id' => 'procedure', 'age_band' => '99-104'], 'clinic', 'age_band'],
    'feature_date fora do formato' => [['procedure_id' => 'procedure', 'feature_date' => '01/06/2026'], 'clinic', 'feature_date'],
    'feature_date futura' => [['procedure_id' => 'procedure', 'feature_date' => '2999-01-01'], 'clinic', 'feature_date'],
]);
