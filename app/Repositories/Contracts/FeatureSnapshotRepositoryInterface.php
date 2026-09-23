<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\DTOs\Ml\PropensityCohortData;
use App\Enums\AgeBand;
use App\Models\FeatureSnapshot;
use Carbon\CarbonImmutable;

interface FeatureSnapshotRepositoryInterface
{
    public function vigentForClient(
        string $clinicId,
        string $clientId,
        ?CarbonImmutable $featureDate = null,
    ): ?FeatureSnapshot;

    public function propensityCohort(
        string $clinicId,
        ?AgeBand $band = null,
        ?CarbonImmutable $featureDate = null,
    ): ?PropensityCohortData;

    /**
     * A data materializada mais recente da clínica até a data pedida (ou de todas, sem ela).
     */
    public function vigentDate(string $clinicId, ?CarbonImmutable $featureDate = null): ?CarbonImmutable;

    public function upsertForDate(string $clinicId, CarbonImmutable $featureDate, array $rows): void;

    public function purgeForClient(string $clinicId, string $clientId): int;
}
