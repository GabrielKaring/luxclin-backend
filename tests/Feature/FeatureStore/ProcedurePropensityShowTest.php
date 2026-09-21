<?php

declare(strict_types=1);

use App\Enums\AgeBand;
use App\Enums\FeatureName;
use App\Models\Clinic;
use App\Models\FeatureSnapshot;
use App\Models\Procedure;
use App\Support\ProcedureFeatureKey;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const PROPENSITY_FEATURE_STORE_TOKEN = 'internal-feature-store-secret-token';

function procedurePropensity(array $query = [], array $headers = []): TestResponse
{
    $url = '/api/internal/feature-store/procedure-propensity';

    if ($query !== []) {
        $url .= '?'.http_build_query($query);
    }

    return test()->getJson($url, array_merge([
        'Authorization' => 'Bearer '.PROPENSITY_FEATURE_STORE_TOKEN,
    ], $headers));
}

function propensitySnapshot(Clinic $clinic, ?AgeBand $band, CarbonImmutable $date, array $procedureCounts = []): void
{
    $values = collect($procedureCounts)
        ->mapWithKeys(fn (int $count, string $procedureId): array => [ProcedureFeatureKey::count($procedureId) => $count])
        ->all();

    if ($band !== null) {
        $values[FeatureName::AgeBandYears->value] = $band->value;
    }

    if ($values === []) {
        $values['appointments_count_lifetime'] = 0;
    }

    FeatureSnapshot::factory()->for($clinic)->on($date)->create([
        'feature_values' => $values,
    ]);
}

beforeEach(function (): void {
    config(['ml.internal_token' => PROPENSITY_FEATURE_STORE_TOKEN]);

    $this->clinic = Clinic::factory()->create();
    $this->band = AgeBand::From25To34;
    $this->featureDate = CarbonImmutable::parse('2026-06-01');
});

it('devolve o agregado sem envelope data com os seis campos do contrato e a lista de procedimentos', function (): void {
    $procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'name' => 'Botox',
        'min_age' => 18,
        'max_age' => 60,
    ]);

    propensitySnapshot($this->clinic, $this->band, $this->featureDate, [$procedure->id => 1]);

    $response = procedurePropensity(
        ['age_band' => $this->band->label(), 'feature_date' => $this->featureDate->toDateString()],
        ['X-Tenant-Id' => $this->clinic->id],
    )->assertOk();

    expect($response->json())->toBe([
        'tenant_id' => $this->clinic->id,
        'age_band' => AgeBand::From25To34->label(),
        'feature_date' => '2026-06-01',
        'feature_version' => 'v1',
        'sample_size' => 1,
        'procedures' => [
            [
                'procedure_id' => $procedure->id,
                'procedure_name' => 'Botox',
                'share' => 1,
                'min_age' => 18,
                'max_age' => 60,
            ],
        ],
    ]);
});

it('devolve age_band nulo, não string vazia nem campo ausente, quando a query não pede faixa', function (): void {
    propensitySnapshot($this->clinic, null, $this->featureDate, []);

    $response = procedurePropensity(
        ['feature_date' => $this->featureDate->toDateString()],
        ['X-Tenant-Id' => $this->clinic->id],
    )->assertOk();

    expect($response->json())->toHaveKey('age_band')
        ->and($response->json('age_band'))->toBeNull();
});

describe('resolução de 404', function (): void {
    it('devolve 404 quando a faixa pedida não tem nenhum cliente na data', function (): void {
        propensitySnapshot($this->clinic, AgeBand::From45To54, $this->featureDate, []);

        procedurePropensity(
            ['age_band' => $this->band->label(), 'feature_date' => $this->featureDate->toDateString()],
            ['X-Tenant-Id' => $this->clinic->id],
        )->assertNotFound()->assertJson(['error' => true, 'code' => 'NOT_FOUND']);
    });

    it('devolve 404 quando a clínica não tem nenhum snapshot na data', function (): void {
        procedurePropensity(
            ['feature_date' => $this->featureDate->toDateString()],
            ['X-Tenant-Id' => $this->clinic->id],
        )->assertNotFound();
    });
});

it('devolve 422 VALIDATION_ERROR, não 404, para age_band fora do enum', function (): void {
    procedurePropensity(
        ['age_band' => '99-104'],
        ['X-Tenant-Id' => $this->clinic->id],
    )->assertUnprocessable()
        ->assertJson(['error' => true, 'code' => 'VALIDATION_ERROR'])
        ->assertJsonPath('details.age_band.0', 'A faixa etária informada não existe nesta fonte.');
});

it('aceita a faixa 65+ enviada percent-encoded na query string', function (): void {
    $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
    propensitySnapshot($this->clinic, AgeBand::From65Up, $this->featureDate, [$procedure->id => 1]);

    $response = test()->getJson(
        '/api/internal/feature-store/procedure-propensity?age_band=65%2B&feature_date='.$this->featureDate->toDateString(),
        [
            'Authorization' => 'Bearer '.PROPENSITY_FEATURE_STORE_TOKEN,
            'X-Tenant-Id' => $this->clinic->id,
        ],
    )->assertOk();

    expect($response->json('age_band'))->toBe(AgeBand::From65Up->label())
        ->and($response->json('sample_size'))->toBe(1);
});

it('ignora tenant_id enviado na query string e usa somente o header X-Tenant-Id para resolver a clínica', function (): void {
    $otherClinic = Clinic::factory()->create();
    $foreignProcedure = Procedure::factory()->create(['clinic_id' => $otherClinic->id]);
    propensitySnapshot($otherClinic, null, $this->featureDate, [$foreignProcedure->id => 1]);

    $ownProcedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
    propensitySnapshot($this->clinic, null, $this->featureDate, [$ownProcedure->id => 1]);

    $response = procedurePropensity(
        ['tenant_id' => $otherClinic->id, 'feature_date' => $this->featureDate->toDateString()],
        ['X-Tenant-Id' => $this->clinic->id],
    )->assertOk();

    expect($response->json('tenant_id'))->toBe($this->clinic->id)
        ->and($response->json('procedures.0.procedure_id'))->toBe($ownProcedure->id);
});

it('devolve 422 quando o header X-Tenant-Id não é um UUID válido', function (): void {
    procedurePropensity(
        ['feature_date' => $this->featureDate->toDateString()],
        ['X-Tenant-Id' => 'nao-e-um-uuid'],
    )->assertUnprocessable()
        ->assertJson(['error' => true, 'code' => 'VALIDATION_ERROR'])
        ->assertJsonPath('details.tenant_id.0', 'O header X-Tenant-Id não é um identificador válido.');
});

it('devolve 422 quando feature_date é uma data futura', function (): void {
    procedurePropensity(
        ['feature_date' => now()->addDay()->toDateString()],
        ['X-Tenant-Id' => $this->clinic->id],
    )->assertUnprocessable()
        ->assertJson(['error' => true, 'code' => 'VALIDATION_ERROR'])
        ->assertJsonPath('details.feature_date.0', 'O campo feature_date não pode ser uma data futura.');
});

it('devolve 422 quando feature_date não está no formato YYYY-MM-DD', function (): void {
    procedurePropensity(
        ['feature_date' => '01/06/2026'],
        ['X-Tenant-Id' => $this->clinic->id],
    )->assertUnprocessable()
        ->assertJson(['error' => true, 'code' => 'VALIDATION_ERROR'])
        ->assertJsonPath('details.feature_date.0', 'O campo feature_date deve estar no formato YYYY-MM-DD.');
});

describe('eco do tenant_id', function (): void {
    it('devolve o tenant_id byte a byte, sem canonizar caixa, mesmo com o header em maiúsculas', function (): void {
        propensitySnapshot($this->clinic, null, $this->featureDate, []);

        $uppercased = strtoupper($this->clinic->id);

        $response = procedurePropensity(
            ['feature_date' => $this->featureDate->toDateString()],
            ['X-Tenant-Id' => $uppercased],
        )->assertOk();

        expect($response->json('tenant_id'))->toBe($uppercased)
            ->and($response->json('tenant_id'))->not->toBe($this->clinic->id);
    });
});

describe('autenticação e validação de entrada', function (): void {
    it('recusa com 401 sem o token de serviço', function (): void {
        test()->getJson(
            '/api/internal/feature-store/procedure-propensity',
            ['X-Tenant-Id' => $this->clinic->id],
        )->assertUnauthorized()
            ->assertJson(['error' => true, 'code' => 'UNAUTHENTICATED']);
    });

    it('devolve 422 quando o header X-Tenant-Id está ausente', function (): void {
        procedurePropensity()
            ->assertUnprocessable()
            ->assertJson(['error' => true, 'code' => 'VALIDATION_ERROR'])
            ->assertJsonPath('details.tenant_id.0', 'O header X-Tenant-Id é obrigatório.');
    });
});

it('resolve o conjunto vigente para uma feature_date passada e devolve a data do conjunto lido, não a pedida', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-06-15'));

    $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);

    propensitySnapshot($this->clinic, $this->band, CarbonImmutable::parse('2026-06-01'), [$procedure->id => 1]);
    propensitySnapshot($this->clinic, $this->band, CarbonImmutable::parse('2026-06-10'), [$procedure->id => 1]);

    $response = procedurePropensity(
        ['age_band' => $this->band->label(), 'feature_date' => '2026-06-05'],
        ['X-Tenant-Id' => $this->clinic->id],
    )->assertOk();

    expect($response->json('feature_date'))->toBe('2026-06-01');

    Carbon::setTestNow();
});

it('não mistura coorte nem procedimento de outra clínica no agregado devolvido', function (): void {
    $otherClinic = Clinic::factory()->create();
    $foreignProcedure = Procedure::factory()->create(['clinic_id' => $otherClinic->id]);
    propensitySnapshot($otherClinic, $this->band, $this->featureDate, [$foreignProcedure->id => 1]);

    $ownProcedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
    propensitySnapshot($this->clinic, $this->band, $this->featureDate, [$ownProcedure->id => 1]);

    $response = procedurePropensity(
        ['age_band' => $this->band->label(), 'feature_date' => $this->featureDate->toDateString()],
        ['X-Tenant-Id' => $this->clinic->id],
    )->assertOk();

    expect($response->json('sample_size'))->toBe(1)
        ->and(collect($response->json('procedures'))->pluck('procedure_id')->all())->toBe([$ownProcedure->id]);

    procedurePropensity(
        ['age_band' => $this->band->label(), 'feature_date' => $this->featureDate->toDateString()],
        ['X-Tenant-Id' => $otherClinic->id],
    )->assertOk()
        ->assertJsonPath('sample_size', 1)
        ->assertJsonPath('procedures.0.procedure_id', $foreignProcedure->id);
});
