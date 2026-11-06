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
     * Os pares (X, Y) das transições de cada cliente: X concluído num dia de atendimento e Y no dia
     * de atendimento seguinte dela, os dois até o corte e a no máximo `$horizonDays` dias. Uma linha
     * por (cliente, X, Y), com os dias da transição X→Y mais recente dela.
     *
     * @param  list<string>  $clientIds
     */
    public function procedureTransitions(
        string $clinicId,
        CarbonImmutable $featureDate,
        array $clientIds,
        int $horizonDays,
    ): Collection;

    /**
     * Os procedimentos do dia seguinte de qualquer transição da cliente, qualquer que seja o
     * procedimento do dia anterior: a base do lift. Uma linha por (cliente, Y).
     *
     * @param  list<string>  $clientIds
     */
    public function nextDayProcedures(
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
