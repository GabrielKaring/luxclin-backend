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

    /**
     * Os procedimentos concluídos no primeiro dia, depois do corte e dentro do horizonte, em que
     * cada cliente com atendimento concluído até o corte voltou. Uma linha por (cliente, procedimento).
     *
     * @param  list<string>  $clientIds
     */
    public function firstReturnProcedures(
        string $clinicId,
        CarbonImmutable $featureDate,
        array $clientIds,
        int $horizonDays,
    ): Collection;
}
