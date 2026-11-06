<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\AgeBand;

/**
 * Contagens das sequências de procedimento de uma clínica, somadas bloco a bloco de clientes.
 * Só guarda números: nenhum identificador de paciente fica retido entre blocos. Como os blocos
 * são disjuntos, somar as contagens distintas de cada bloco dá a contagem distinta da clínica.
 *
 * Os dias até o próximo procedimento ficam num histograma (dia → pacientes), cujo tamanho
 * depende do horizonte e do catálogo de procedimentos, não do número de clientes.
 */
final class ProcedureSequenceTally
{
    /** @var array<string, ?AgeBand> */
    private array $scopes = [];

    /** @var array<string, int> */
    private array $bandSizes = [];

    /** @var array<string, array<string, int>> */
    private array $bandCounts = [];

    /** @var array<string, array<string, int>> */
    private array $cohorts = [];

    /** @var array<string, array<string, array<string, array<int, int>>>> */
    private array $days = [];

    public function addScope(string $scope, ?AgeBand $band): void
    {
        $this->scopes[$scope] ??= $band;
    }

    /**
     * @param  array<string, int>  $nextCounts  pacientes distintas por procedimento feito no dia de atendimento seguinte
     */
    public function addBase(string $scope, int $clients, array $nextCounts): void
    {
        $this->bandSizes[$scope] = ($this->bandSizes[$scope] ?? 0) + $clients;

        foreach ($nextCounts as $procedureId => $count) {
            $this->bandCounts[$scope][$procedureId] = ($this->bandCounts[$scope][$procedureId] ?? 0) + $count;
        }
    }

    public function addCohort(string $scope, string $procedureId, int $clients): void
    {
        $this->cohorts[$scope][$procedureId] = ($this->cohorts[$scope][$procedureId] ?? 0) + $clients;
    }

    public function addPair(string $scope, string $procedureId, string $nextProcedureId, int $days): void
    {
        $this->days[$scope][$procedureId][$nextProcedureId][$days] =
            ($this->days[$scope][$procedureId][$nextProcedureId][$days] ?? 0) + 1;
    }

    /**
     * @return array<string, ?AgeBand>
     */
    public function scopes(): array
    {
        return $this->scopes;
    }

    public function bandSize(string $scope): int
    {
        return $this->bandSizes[$scope] ?? 0;
    }

    public function bandCount(string $scope, string $procedureId): int
    {
        return $this->bandCounts[$scope][$procedureId] ?? 0;
    }

    /**
     * @return array<string, int> pacientes distintas por procedimento X
     */
    public function cohorts(string $scope): array
    {
        return $this->cohorts[$scope] ?? [];
    }

    /**
     * @return array<string, array<int, int>> histograma de dias por procedimento Y feito no dia de atendimento seguinte ao de X
     */
    public function nextDays(string $scope, string $procedureId): array
    {
        return $this->days[$scope][$procedureId] ?? [];
    }
}
