<?php

declare(strict_types=1);

use App\DTOs\Ml\PropensityCohortData;
use App\Enums\AgeBand;
use App\Enums\FeatureName;
use App\Models\Clinic;
use App\Models\FeatureSnapshot;
use App\Models\ProcedureSequence;
use App\Repositories\Contracts\FeatureSnapshotRepositoryInterface;
use App\Repositories\Contracts\FeatureSourceRepositoryInterface;
use App\Repositories\Contracts\ProcedureSequenceRepositoryInterface;
use App\Services\Ml\FeatureCompletenessService;
use App\Services\Ml\FeatureMaterializationService;
use App\Services\Ml\ProcedureSequenceMaterializationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function bulkClinicClients(string $clinicId, int $count, CarbonImmutable $createdAt): array
{
    $rows = [];
    $timestamp = $createdAt->toDateTimeString();

    for ($i = 0; $i < $count; $i++) {
        $rows[] = [
            'id' => (string) Str::uuid(),
            'clinic_id' => $clinicId,
            'name' => "Cliente {$i}",
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ];
    }

    foreach (array_chunk($rows, 500) as $chunk) {
        DB::table('users')->insert($chunk);
    }

    return array_map(fn (array $row): string => $row['id'], $rows);
}

function passthroughFeatureSnapshotRepository(FeatureSnapshotRepositoryInterface $real, Closure $onUpsert): FeatureSnapshotRepositoryInterface
{
    return new class($real, $onUpsert) implements FeatureSnapshotRepositoryInterface
    {
        public function __construct(
            private readonly FeatureSnapshotRepositoryInterface $real,
            private readonly Closure $onUpsert,
        ) {}

        public function vigentForClient(string $clinicId, string $clientId, ?CarbonImmutable $featureDate = null): ?FeatureSnapshot
        {
            return $this->real->vigentForClient($clinicId, $clientId, $featureDate);
        }

        public function propensityCohort(string $clinicId, ?AgeBand $band = null, ?CarbonImmutable $featureDate = null): ?PropensityCohortData
        {
            return $this->real->propensityCohort($clinicId, $band, $featureDate);
        }

        public function vigentDate(string $clinicId, ?CarbonImmutable $featureDate = null): ?CarbonImmutable
        {
            return $this->real->vigentDate($clinicId, $featureDate);
        }

        public function versionOn(string $clinicId, CarbonImmutable $featureDate): ?string
        {
            return $this->real->versionOn($clinicId, $featureDate);
        }

        public function onDate(string $clinicId, CarbonImmutable $featureDate): LazyCollection
        {
            return $this->real->onDate($clinicId, $featureDate);
        }

        public function upsertForDate(string $clinicId, CarbonImmutable $featureDate, array $rows): void
        {
            $this->real->upsertForDate($clinicId, $featureDate, $rows);

            ($this->onUpsert)();
        }

        public function purgeForClient(string $clinicId, string $clientId): int
        {
            return $this->real->purgeForClient($clinicId, $clientId);
        }
    };
}

beforeEach(function (): void {
    $this->featureDate = CarbonImmutable::parse('2026-06-15');
    $this->clinic = Clinic::factory()->create();

    $this->source = Mockery::mock(FeatureSourceRepositoryInterface::class);
    $this->source->shouldReceive('appointmentAggregates')->andReturn(collect());
    $this->source->shouldReceive('procedureHistory')->andReturn(collect());

    $this->sequences = Mockery::mock(ProcedureSequenceMaterializationService::class);
    $this->sequences->shouldReceive('accumulate');
    $this->sequences->shouldReceive('rowsFrom')->andReturn([]);

    $this->sequenceStore = Mockery::mock(ProcedureSequenceRepositoryInterface::class);
});

it('grava um snapshot por cliente e soma a completude de todos os blocos quando a clínica passa de mil elegíveis', function (): void {
    $clientIds = bulkClinicClients($this->clinic->id, 1001, $this->featureDate->subDays(200));

    $clientObjects = collect($clientIds)->map(fn (string $id): object => (object) [
        'id' => $id,
        'birth_date' => null,
        'created_at' => $this->featureDate->subDays(200)->toDateTimeString(),
    ]);

    $this->source->shouldReceive('eligibleClients')->andReturn(LazyCollection::make($clientObjects));

    $this->sequenceStore->shouldReceive('replaceForDate')->once();

    $service = new FeatureMaterializationService(
        $this->source,
        app(FeatureSnapshotRepositoryInterface::class),
        $this->sequences,
        $this->sequenceStore,
        app(FeatureCompletenessService::class),
    );

    $measure = $service->materializeForClinic($this->clinic->id, $this->featureDate, minHistoryDays: 0);

    $chargedCount = count(FeatureName::alwaysFilled());

    expect(FeatureSnapshot::query()->where('clinic_id', $this->clinic->id)->count())->toBe(1001)
        ->and($measure->measuredClients)->toBe(1001)
        ->and($measure->skippedClients)->toBe(0)
        ->and($measure->totalValues)->toBe(1001 * $chargedCount)
        ->and($measure->filledValues)->toBe($measure->totalValues)
        ->and($measure->nullsByFeature)->toBe([]);
});

it('não deixa nenhum snapshot gravado da execução quando um bloco intermediário falha, inclusive os já gravados antes da falha', function (): void {
    $clientIds = bulkClinicClients($this->clinic->id, 1001, $this->featureDate->subDays(200));

    $clientObjects = collect($clientIds)->map(fn (string $id): object => (object) [
        'id' => $id,
        'birth_date' => null,
        'created_at' => $this->featureDate->subDays(200)->toDateTimeString(),
    ]);

    $this->source->shouldReceive('eligibleClients')->andReturn(LazyCollection::make($clientObjects));

    $this->sequenceStore->shouldNotReceive('replaceForDate');

    $calls = 0;
    $snapshotRepository = passthroughFeatureSnapshotRepository(
        app(FeatureSnapshotRepositoryInterface::class),
        function () use (&$calls): void {
            $calls++;

            if ($calls === 2) {
                throw new RuntimeException('falha ao gravar o segundo bloco');
            }
        },
    );

    $service = new FeatureMaterializationService(
        $this->source,
        $snapshotRepository,
        $this->sequences,
        $this->sequenceStore,
        app(FeatureCompletenessService::class),
    );

    expect(fn () => $service->materializeForClinic($this->clinic->id, $this->featureDate, minHistoryDays: 0))
        ->toThrow(RuntimeException::class, 'falha ao gravar o segundo bloco');

    expect(FeatureSnapshot::query()->where('clinic_id', $this->clinic->id)->count())->toBe(0)
        ->and(ProcedureSequence::query()->where('clinic_id', $this->clinic->id)->count())->toBe(0);
});
