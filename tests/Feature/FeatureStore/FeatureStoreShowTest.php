<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\FeatureSnapshot;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const FEATURE_STORE_TOKEN = 'internal-feature-store-secret-token';

function featureStoreShow(string $clientId, array $headers = [], ?string $featureDate = null): TestResponse
{
    $url = "/api/internal/feature-store/clients/{$clientId}";

    if ($featureDate !== null) {
        $url .= '?feature_date='.$featureDate;
    }

    return test()->getJson($url, array_merge([
        'Authorization' => 'Bearer '.FEATURE_STORE_TOKEN,
    ], $headers));
}

beforeEach(function (): void {
    config(['ml.internal_token' => FEATURE_STORE_TOKEN]);

    $this->clinic = Clinic::factory()->create();
    $this->client = User::factory()->create(['clinic_id' => $this->clinic->id]);
});

it('devolve o snapshot vigente sem o envelope data e com os seis campos do contrato', function (): void {
    FeatureSnapshot::factory()->for($this->clinic)->create([
        'client_id' => $this->client->id,
        'feature_date' => '2026-05-10',
        'feature_version' => 'v1',
        'history_days' => 120,
        'feature_values' => ['ltv' => 250.5, 'churn_risk' => null],
    ]);

    $response = featureStoreShow($this->client->id, ['X-Tenant-Id' => $this->clinic->id])
        ->assertOk();

    expect($response->json())->toBe([
        'tenant_id' => $this->clinic->id,
        'client_id' => $this->client->id,
        'feature_date' => '2026-05-10',
        'feature_version' => 'v1',
        'history_days' => 120,
        'values' => ['ltv' => 250.5, 'churn_risk' => null],
    ]);
});

it('resolve o snapshot vigente para uma feature_date passada, e não o mais recente materializado', function (): void {
    FeatureSnapshot::factory()->for($this->clinic)->create([
        'client_id' => $this->client->id,
        'feature_date' => '2026-05-01',
        'feature_values' => ['ltv' => 100.25],
    ]);

    FeatureSnapshot::factory()->for($this->clinic)->create([
        'client_id' => $this->client->id,
        'feature_date' => '2026-05-20',
        'feature_values' => ['ltv' => 300.0],
    ]);

    $response = featureStoreShow($this->client->id, ['X-Tenant-Id' => $this->clinic->id], '2026-05-10')
        ->assertOk();

    expect($response->json('feature_date'))->toBe('2026-05-01')
        ->and($response->json('values'))->toBe(['ltv' => 100.25]);
});

it('devolve 404 para cliente sem nenhum snapshot na clínica', function (): void {
    featureStoreShow($this->client->id, ['X-Tenant-Id' => $this->clinic->id])
        ->assertNotFound()
        ->assertJson([
            'error' => true,
            'code' => 'NOT_FOUND',
        ]);
});

it('devolve 404 ao pedir snapshot de outra clínica via X-Tenant-Id, mesmo com client_id existente', function (): void {
    FeatureSnapshot::factory()->for($this->clinic)->create([
        'client_id' => $this->client->id,
        'feature_date' => '2026-05-10',
    ]);

    $otherClinic = Clinic::factory()->create();

    featureStoreShow($this->client->id, ['X-Tenant-Id' => $otherClinic->id])
        ->assertNotFound();
});

describe('autenticação por token de serviço', function (): void {
    it('recusa com 401 idêntico a ausência de bearer, bearer errado e segredo não configurado', function (): void {
        $withoutBearer = test()->getJson(
            "/api/internal/feature-store/clients/{$this->client->id}",
            ['X-Tenant-Id' => $this->clinic->id],
        )->assertUnauthorized()->json();

        $wrongBearer = featureStoreShow($this->client->id, [
            'X-Tenant-Id' => $this->clinic->id,
            'Authorization' => 'Bearer token-errado',
        ])->assertUnauthorized()->json();

        config(['ml.internal_token' => '']);

        $missingSecret = featureStoreShow($this->client->id, ['X-Tenant-Id' => $this->clinic->id])
            ->assertUnauthorized()
            ->json();

        $expected = [
            'error' => true,
            'code' => 'UNAUTHENTICATED',
            'message' => 'Não autenticado.',
        ];

        expect($withoutBearer)->toBe($expected)
            ->and($wrongBearer)->toBe($expected)
            ->and($missingSecret)->toBe($expected);
    });
});

describe('validação da entrada', function (): void {
    it('devolve 422 com X-Tenant-Id ausente', function (): void {
        featureStoreShow($this->client->id)
            ->assertUnprocessable()
            ->assertJson(['error' => true, 'code' => 'VALIDATION_ERROR'])
            ->assertJsonPath('details.tenant_id.0', 'O header X-Tenant-Id é obrigatório.');
    });

    it('devolve 422 com X-Tenant-Id que não é uuid', function (): void {
        featureStoreShow($this->client->id, ['X-Tenant-Id' => 'nao-e-um-uuid'])
            ->assertUnprocessable()
            ->assertJsonPath('details.tenant_id.0', 'O header X-Tenant-Id não é um identificador válido.');
    });

    it('devolve 422 para feature_date no futuro', function (): void {
        Carbon::setTestNow(Carbon::parse('2026-05-10'));

        featureStoreShow($this->client->id, ['X-Tenant-Id' => $this->clinic->id], '2026-05-11')
            ->assertUnprocessable()
            ->assertJsonPath('details.feature_date.0', 'O campo feature_date não pode ser uma data futura.');

        Carbon::setTestNow();
    });

    it('devolve 422 para feature_date fora do formato YYYY-MM-DD', function (): void {
        featureStoreShow($this->client->id, ['X-Tenant-Id' => $this->clinic->id], '10-05-2026')
            ->assertUnprocessable()
            ->assertJsonPath('details.feature_date.0', 'O campo feature_date deve estar no formato YYYY-MM-DD.');
    });
});

it('devolve 404 quando o client_id do segmento de rota não é um uuid', function (): void {
    featureStoreShow('nao-e-um-uuid', ['X-Tenant-Id' => $this->clinic->id])
        ->assertNotFound();
});

it('serializa values como objeto vazio, não como lista, quando não há features materializadas', function (): void {
    FeatureSnapshot::factory()->for($this->clinic)->create([
        'client_id' => $this->client->id,
        'feature_date' => '2026-05-10',
        'feature_values' => [],
    ]);

    $response = featureStoreShow($this->client->id, ['X-Tenant-Id' => $this->clinic->id])
        ->assertOk();

    expect($response->getContent())->toContain('"values":{}')
        ->not->toContain('"values":[]');
});

it('conta no teto de leitura da clínica só a requisição com token válido, e a rajada de token inválido não esgota o balde dela', function (): void {
    config(['ml.internal_rate_limit_per_minute' => 2]);

    $invalid = fn (): TestResponse => featureStoreShow($this->client->id, [
        'X-Tenant-Id' => $this->clinic->id,
        'Authorization' => 'Bearer token-errado',
    ]);
    $valid = fn (): TestResponse => featureStoreShow($this->client->id, ['X-Tenant-Id' => $this->clinic->id]);

    $invalid()->assertUnauthorized();
    $invalid()->assertUnauthorized();
    $invalid()->assertUnauthorized();

    $valid()->assertNotFound();
    $valid()->assertNotFound();

    $valid()->assertStatus(429)
        ->assertJson(['error' => true, 'code' => 'TOO_MANY_REQUESTS']);
});
