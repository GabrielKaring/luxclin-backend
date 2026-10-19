<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;

interface FeatureSourceRepositoryInterface
{
    public function eligibleClients(string $clinicId, CarbonImmutable $featureDate): LazyCollection;

    /**
     * @param  list<string>  $clientIds
     */
    public function appointmentAggregates(
        string $clinicId,
        CarbonImmutable $featureDate,
        array $clientIds,
        ?int $windowDays = null,
    ): Collection;

    /**
     * @param  list<string>  $clientIds
     */
    public function procedureHistory(string $clinicId, CarbonImmutable $featureDate, array $clientIds): Collection;

    /**
     * @param  list<string>  $clientIds
     */
    public function procedureTransitions(
        string $clinicId,
        CarbonImmutable $featureDate,
        array $clientIds,
        int $horizonDays,
    ): Collection;

    /**
     * @param  list<string>  $clientIds
     */
    public function firstAppointmentTransitions(
        string $clinicId,
        CarbonImmutable $featureDate,
        array $clientIds,
        int $horizonDays,
    ): Collection;
}
