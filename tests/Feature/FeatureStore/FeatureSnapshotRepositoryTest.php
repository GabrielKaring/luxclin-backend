<?php

declare(strict_types=1);

use App\Enums\AgeBand;
use App\Enums\FeatureName;
use App\Models\Clinic;
use App\Models\FeatureSnapshot;
use App\Models\User;
use App\Repositories\Contracts\FeatureSnapshotRepositoryInterface;
use App\Support\ProcedureFeatureKey;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->repository = app(FeatureSnapshotRepositoryInterface::class);

    $this->clinic = Clinic::factory()->create();
    $this->client = User::factory()->create(['clinic_id' => $this->clinic->id]);
});

describe('vigentForClient', function (): void {
    it('devolve o snapshot mais recente cuja data não ultrapassa a data pedida, incluindo empate exato', function (): void {
        FeatureSnapshot::factory()->for($this->clinic)->create([
            'client_id' => $this->client->id,
            'feature_date' => '2026-05-01',
            'feature_values' => ['ltv' => 100.0],
        ]);

        $onRequestedDate = FeatureSnapshot::factory()->for($this->clinic)->create([
            'client_id' => $this->client->id,
            'feature_date' => '2026-05-10',
            'feature_values' => ['ltv' => 200.5, 'churn_risk' => null],
        ]);

        FeatureSnapshot::factory()->for($this->clinic)->create([
            'client_id' => $this->client->id,
            'feature_date' => '2026-05-20',
            'feature_values' => ['ltv' => 300.0],
        ]);

        $found = $this->repository->vigentForClient(
            $this->clinic->id,
            $this->client->id,
            CarbonImmutable::parse('2026-05-10'),
        );

        expect($found->id)->toBe($onRequestedDate->id)
            ->and($found->feature_values)->toBe(['ltv' => 200.5, 'churn_risk' => null]);
    });

    it('sem data pedida, devolve o snapshot mais recente que existir', function (): void {
        FeatureSnapshot::factory()->for($this->clinic)->create([
            'client_id' => $this->client->id,
            'feature_date' => '2026-05-01',
        ]);

        $mostRecent = FeatureSnapshot::factory()->for($this->clinic)->create([
            'client_id' => $this->client->id,
            'feature_date' => '2026-05-20',
        ]);

        $found = $this->repository->vigentForClient($this->clinic->id, $this->client->id);

        expect($found->id)->toBe($mostRecent->id);
    });

    it('devolve null para cliente sem nenhum snapshot na clínica', function (): void {
        $found = $this->repository->vigentForClient($this->clinic->id, $this->client->id);

        expect($found)->toBeNull();
    });

    it('devolve null quando a data pedida é anterior a todos os snapshots do cliente', function (): void {
        FeatureSnapshot::factory()->for($this->clinic)->create([
            'client_id' => $this->client->id,
            'feature_date' => '2026-05-10',
        ]);

        $found = $this->repository->vigentForClient(
            $this->clinic->id,
            $this->client->id,
            CarbonImmutable::parse('2026-05-01'),
        );

        expect($found)->toBeNull();
    });

    it('nunca devolve snapshot de outra clínica, mesmo com client_id válido', function (?User $authenticatedAs): void {
        $otherClinic = Clinic::factory()->create();

        FeatureSnapshot::factory()->for($otherClinic)->create([
            'client_id' => $this->client->id,
            'feature_date' => '2026-05-10',
        ]);

        if ($authenticatedAs !== null) {
            Passport::actingAs($authenticatedAs);
        }

        $found = $this->repository->vigentForClient($this->clinic->id, $this->client->id);

        expect($found)->toBeNull();
    })->with([
        'sem usuário autenticado' => [null],
        'com usuário autenticado de outra clínica' => [fn (): User => User::factory()->create()],
    ]);
});

describe('upsertForDate', function (): void {
    it('sobrescreve o vetor do cliente ao reprocessar a mesma data, sem empilhar nova linha', function (): void {
        $date = CarbonImmutable::parse('2026-05-10');

        $this->repository->upsertForDate($this->clinic->id, $date, [[
            'client_id' => $this->client->id,
            'feature_version' => 'v1',
            'history_days' => 90,
            'feature_values' => ['ltv' => 100.0],
        ]]);

        $originalUpdatedAt = FeatureSnapshot::query()->first()->updated_at;

        $this->travel(1)->minutes();

        $this->repository->upsertForDate($this->clinic->id, $date, [[
            'client_id' => $this->client->id,
            'feature_version' => 'v2',
            'history_days' => 120,
            'feature_values' => ['ltv' => 250.5],
        ]]);

        expect(FeatureSnapshot::query()->count())->toBe(1);

        $snapshot = FeatureSnapshot::query()->first();

        expect($snapshot->feature_version)->toBe('v2')
            ->and($snapshot->history_days)->toBe(120)
            ->and($snapshot->feature_values)->toBe(['ltv' => 250.5])
            ->and($snapshot->updated_at->greaterThan($originalUpdatedAt))->toBeTrue();
    });

    it('com $rows vazio não grava nada e não estoura', function (): void {
        $this->repository->upsertForDate($this->clinic->id, CarbonImmutable::parse('2026-05-10'), []);

        expect(FeatureSnapshot::query()->count())->toBe(0);
    });

    it('com client_id duplicado no mesmo lote, a última linha vence sem erro do Postgres', function (): void {
        $this->repository->upsertForDate($this->clinic->id, CarbonImmutable::parse('2026-05-10'), [
            [
                'client_id' => $this->client->id,
                'feature_version' => 'v1',
                'history_days' => 10,
                'feature_values' => ['ltv' => 1.5],
            ],
            [
                'client_id' => $this->client->id,
                'feature_version' => 'v2',
                'history_days' => 20,
                'feature_values' => ['ltv' => 2.5],
            ],
        ]);

        expect(FeatureSnapshot::query()->count())->toBe(1);

        $snapshot = FeatureSnapshot::query()->first();

        expect($snapshot->feature_version)->toBe('v2')
            ->and($snapshot->feature_values)->toBe(['ltv' => 2.5]);
    });

    it('grava sob o clinic_id recebido por argumento, mesmo com usuário autenticado de outra clínica', function (): void {
        $otherClinic = Clinic::factory()->create();
        Passport::actingAs(User::factory()->create(['clinic_id' => $otherClinic->id]));

        $this->repository->upsertForDate($this->clinic->id, CarbonImmutable::parse('2026-05-10'), [[
            'client_id' => $this->client->id,
            'feature_version' => 'v1',
            'history_days' => 30,
            'feature_values' => ['ltv' => 10.0],
        ]]);

        $snapshot = FeatureSnapshot::query()->withoutGlobalScopes()->first();

        expect($snapshot->clinic_id)->toBe($this->clinic->id);
    });
});

describe('propensityCohort', function (): void {
    it('devolve null quando não há snapshot da clínica até a data pedida', function (?CarbonImmutable $featureDate): void {
        FeatureSnapshot::factory()->for($this->clinic)->create(['feature_date' => '2026-06-10']);

        $result = $this->repository->propensityCohort($this->clinic->id, featureDate: $featureDate);

        expect($result)->toBeNull();
    })->with([
        'data anterior a qualquer snapshot' => [fn (): CarbonImmutable => CarbonImmutable::parse('2026-06-01')],
        'clínica sem nenhum snapshot' => [fn (): CarbonImmutable => CarbonImmutable::parse('2026-05-01')],
    ]);

    it('resolve o conjunto vigente pela data mais recente que não ultrapassa a pedida, sem contagem vazar de um conjunto para outro', function (): void {
        FeatureSnapshot::factory()->for($this->clinic)->create([
            'feature_date' => '2026-06-01',
            'feature_version' => 'v1',
            'feature_values' => [ProcedureFeatureKey::count('p1') => 1],
        ]);

        FeatureSnapshot::factory()->for($this->clinic)->create([
            'feature_date' => '2026-06-20',
            'feature_version' => 'v2',
            'feature_values' => [
                ProcedureFeatureKey::count('p1') => 5,
                ProcedureFeatureKey::count('p2') => 9,
            ],
        ]);

        $pastSet = $this->repository->propensityCohort($this->clinic->id, featureDate: CarbonImmutable::parse('2026-06-10'));

        expect($pastSet->featureDate->toDateString())->toBe('2026-06-01')
            ->and($pastSet->featureVersion)->toBe('v1')
            ->and($pastSet->clientsByProcedure)->toBe(['p1' => 1]);

        $futureSet = $this->repository->propensityCohort($this->clinic->id, featureDate: CarbonImmutable::parse('2026-07-01'));

        expect($futureSet->featureDate->toDateString())->toBe('2026-06-20')
            ->and($futureSet->featureVersion)->toBe('v2')
            ->and($futureSet->clientsByProcedure)->toBe(['p1' => 1, 'p2' => 1]);
    });

    it('sampleSize e clientsByProcedure só contam clientes da faixa pedida, e procedimento sem realização na faixa fica fora da lista', function (): void {
        $band = AgeBand::From25To34;

        FeatureSnapshot::factory()->for($this->clinic)->create([
            'feature_date' => '2026-06-01',
            'feature_values' => [
                FeatureName::AgeBandYears->value => $band->value,
                ProcedureFeatureKey::count('p1') => 2,
                ProcedureFeatureKey::count('p2') => 0,
            ],
        ]);

        FeatureSnapshot::factory()->for($this->clinic)->create([
            'feature_date' => '2026-06-01',
            'feature_values' => [
                FeatureName::AgeBandYears->value => $band->value,
                ProcedureFeatureKey::count('p1') => 1,
            ],
        ]);

        FeatureSnapshot::factory()->for($this->clinic)->create([
            'feature_date' => '2026-06-01',
            'feature_values' => [
                FeatureName::AgeBandYears->value => AgeBand::From45To54->value,
                ProcedureFeatureKey::count('p1') => 9,
            ],
        ]);

        $result = $this->repository->propensityCohort($this->clinic->id, $band, CarbonImmutable::parse('2026-06-01'));

        expect($result->sampleSize)->toBe(2)
            ->and($result->clientsByProcedure)->toBe(['p1' => 2])
            ->and($result->clientsByProcedure)->not->toHaveKey('p2');
    });

    it('sem faixa pedida, o agregado geral inclui clientes sem idade conhecida', function (): void {
        FeatureSnapshot::factory()->for($this->clinic)->create([
            'feature_date' => '2026-06-01',
            'feature_values' => [FeatureName::AgeBandYears->value => AgeBand::From25To34->value],
        ]);

        FeatureSnapshot::factory()->for($this->clinic)->create([
            'feature_date' => '2026-06-01',
            'feature_values' => [FeatureName::AppointmentsCountLifetime->value => 3],
        ]);

        $result = $this->repository->propensityCohort($this->clinic->id, featureDate: CarbonImmutable::parse('2026-06-01'));

        expect($result->sampleSize)->toBe(2);
    });

    it('conta só as chaves de contagem de procedimento, ignorando feature textual e a chave de dias desde a última', function (): void {
        FeatureSnapshot::factory()->for($this->clinic)->create([
            'feature_date' => '2026-06-01',
            'feature_values' => [
                'some_text_feature' => 'lorem ipsum',
                ProcedureFeatureKey::count('p1') => 3,
                ProcedureFeatureKey::daysSinceLast('p1') => 15,
            ],
        ]);

        $result = $this->repository->propensityCohort($this->clinic->id, featureDate: CarbonImmutable::parse('2026-06-01'));

        expect($result->clientsByProcedure)->toBe(['p1' => 1]);
    });

    it('conta procedimento cujo identificador contém sublinhado ou coringa de LIKE sem colidir com outra chave', function (): void {
        FeatureSnapshot::factory()->for($this->clinic)->create([
            'feature_date' => '2026-06-01',
            'feature_values' => [
                ProcedureFeatureKey::count('a_b') => 2,
                ProcedureFeatureKey::count('c%d') => 1,
            ],
        ]);

        $result = $this->repository->propensityCohort($this->clinic->id, featureDate: CarbonImmutable::parse('2026-06-01'));

        expect($result->clientsByProcedure)->toBe(['a_b' => 1, 'c%d' => 1]);
    });

    it('não mistura snapshot de outra clínica na amostra nem na contagem por procedimento', function (): void {
        $otherClinic = Clinic::factory()->create();

        FeatureSnapshot::factory()->for($otherClinic)->create([
            'feature_date' => '2026-06-01',
            'feature_values' => [ProcedureFeatureKey::count('p1') => 9],
        ]);

        FeatureSnapshot::factory()->for($this->clinic)->create([
            'feature_date' => '2026-06-01',
            'feature_values' => [ProcedureFeatureKey::count('p1') => 1],
        ]);

        $result = $this->repository->propensityCohort($this->clinic->id, featureDate: CarbonImmutable::parse('2026-06-01'));

        expect($result->sampleSize)->toBe(1)
            ->and($result->clientsByProcedure)->toBe(['p1' => 1]);
    });

    it('coorte existente mas vazia na faixa pedida devolve sampleSize zero com data e versão preenchidas', function (): void {
        FeatureSnapshot::factory()->for($this->clinic)->create([
            'feature_date' => '2026-06-01',
            'feature_version' => 'v3',
            'feature_values' => [FeatureName::AgeBandYears->value => AgeBand::From25To34->value],
        ]);

        $result = $this->repository->propensityCohort($this->clinic->id, AgeBand::From65Up, CarbonImmutable::parse('2026-06-01'));

        expect($result)->not->toBeNull()
            ->and($result->sampleSize)->toBe(0)
            ->and($result->featureVersion)->toBe('v3')
            ->and($result->featureDate->toDateString())->toBe('2026-06-01')
            ->and($result->clientsByProcedure)->toBe([]);
    });
});
