<?php

declare(strict_types=1);

namespace App\Services\Analytics\Contracts;

use App\DTOs\Analytics\AgeBandRecommendationData;
use App\DTOs\Analytics\ClientRecommendationData;
use App\Enums\AgeBand;
use App\Exceptions\MlServiceUnavailableException;

interface PropensityClientInterface
{
    /**
     * `null` quando o serviço de ML não tem agregado da faixa para a clínica.
     *
     * @throws MlServiceUnavailableException
     */
    public function forAgeBand(string $clinicId, AgeBand $band): ?AgeBandRecommendationData;

    /**
     * `null` quando o serviço de ML não tem o paciente na clínica.
     *
     * @throws MlServiceUnavailableException
     */
    public function forClient(string $clinicId, string $clientId): ?ClientRecommendationData;
}
