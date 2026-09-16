<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\FeatureSnapshot;
use Carbon\CarbonImmutable;

interface FeatureSnapshotRepositoryInterface
{
    public function vigentForClient(
        string $clinicId,
        string $clientId,
        ?CarbonImmutable $featureDate = null,
    ): ?FeatureSnapshot;

    public function upsertForDate(string $clinicId, CarbonImmutable $featureDate, array $rows): void;

    public function purgeForClient(string $clinicId, string $clientId): int;
}
