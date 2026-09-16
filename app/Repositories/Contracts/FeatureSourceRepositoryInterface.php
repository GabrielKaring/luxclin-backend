<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

interface FeatureSourceRepositoryInterface
{
    public function eligibleClients(string $clinicId, CarbonImmutable $featureDate): Collection;

    public function appointmentAggregates(
        string $clinicId,
        CarbonImmutable $featureDate,
        ?int $windowDays = null,
    ): Collection;

    public function procedureHistory(string $clinicId, CarbonImmutable $featureDate): Collection;
}
