<?php

declare(strict_types=1);

namespace App\Services\Ml;

use App\DTOs\Ml\FeatureCompletenessData;
use App\DTOs\Ml\FeatureStoreBuildData;
use App\Enums\PlanModule;
use App\Exceptions\ClinicNotFoundException;
use App\Exceptions\ClinicOutsideFeatureStoreException;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\FeatureSnapshotRepositoryInterface;
use App\Services\Billing\EntitlementService;
use App\Services\Clinic\ClinicAccessService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class FeatureStoreBuildService
{
    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly FeatureMaterializationService $materialization,
        private readonly EntitlementService $entitlements,
        private readonly ClinicAccessService $access,
        private readonly FeatureSnapshotRepositoryInterface $snapshots,
    ) {}

    /**
     * Com `$staleOnly`, só materializa a clínica cuja data vigente até `$featureDate` foi gravada
     * numa `feature_version` diferente da atual; as outras, inclusive a que nunca foi materializada,
     * voltam em `skippedClinicIds`.
     */
    public function buildForDate(
        CarbonImmutable $featureDate,
        ?string $clinicId = null,
        bool $staleOnly = false,
    ): FeatureStoreBuildData {
        $threshold = (float) config('ml.min_completeness');
        $minHistoryDays = (int) config('ml.min_history_days');
        $outcomes = [];
        $skipped = [];

        foreach ($this->resolveClinics($clinicId) as $id) {
            if ($staleOnly && ! $this->isStale($id, $featureDate)) {
                $skipped[] = $id;

                continue;
            }

            $measure = $this->materialization->materializeForClinic($id, $featureDate, $minHistoryDays);

            $outcomes[$id] = $measure;

            $this->report($id, $featureDate, $measure, $threshold);
        }

        return new FeatureStoreBuildData($featureDate, $threshold, $outcomes, $skipped);
    }

    private function isStale(string $clinicId, CarbonImmutable $featureDate): bool
    {
        $vigent = $this->snapshots->vigentDate($clinicId, $featureDate);

        return $vigent !== null
            && $this->snapshots->versionOn($clinicId, $vigent) !== (string) config('ml.feature_version');
    }

    /**
     * @return list<string>
     */
    private function resolveClinics(?string $clinicId): array
    {
        if ($clinicId === null) {
            return array_values(array_filter($this->clinics->activeIds(), fn (string $id): bool => $this->isServed($id)));
        }

        if (! Str::isUuid($clinicId) || ! $this->clinics->exists($clinicId)) {
            throw ClinicNotFoundException::withId($clinicId);
        }

        if (! $this->isServed($clinicId)) {
            throw ClinicOutsideFeatureStoreException::withId($clinicId);
        }

        return [$clinicId];
    }

    // Só materializa para quem pode ler o resultado: módulo no plano e acesso não bloqueado.
    private function isServed(string $clinicId): bool
    {
        $clinic = $this->clinics->find($clinicId);

        return $clinic !== null
            && $this->entitlements->hasModule($clinic, PlanModule::PredictiveAnalytics)
            && $this->access->accessOf($clinic)->status->allowsReads();
    }

    private function report(
        string $clinicId,
        CarbonImmutable $featureDate,
        FeatureCompletenessData $measure,
        float $threshold,
    ): void {
        $context = [
            'clinic_id' => $clinicId,
            'feature_date' => $featureDate->toDateString(),
            'feature_version' => config('ml.feature_version'),
            'measured_clients' => $measure->measuredClients,
            'skipped_clients' => $measure->skippedClients,
            'completeness' => $measure->fraction(),
            'min_completeness' => $threshold,
        ];

        if (! $measure->isBelow($threshold)) {
            Log::info('Feature store materializada.', $context);

            return;
        }

        Log::warning('Completude da feature store abaixo do mínimo.', [
            ...$context,
            'nulls_by_feature' => $measure->nullsByFeature,
        ]);
    }
}
