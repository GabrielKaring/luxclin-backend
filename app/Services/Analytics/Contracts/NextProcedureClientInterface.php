<?php

declare(strict_types=1);

namespace App\Services\Analytics\Contracts;

use App\DTOs\Analytics\PatientNextProcedureData;
use App\DTOs\Analytics\ProcedureRulesData;
use App\Enums\AgeBand;
use App\Exceptions\MlServiceUnavailableException;

interface NextProcedureClientInterface
{
    /**
     * `null` quando o serviço de ML não tem sequência que parta do procedimento na clínica, nem
     * na faixa nem no geral.
     *
     * @throws MlServiceUnavailableException
     */
    public function forProcedure(string $clinicId, string $procedureId, AgeBand $band): ?ProcedureRulesData;

    /**
     * `null` quando o serviço de ML não tem o paciente na clínica.
     *
     * @throws MlServiceUnavailableException
     */
    public function forClient(string $clinicId, string $clientId): ?PatientNextProcedureData;
}
