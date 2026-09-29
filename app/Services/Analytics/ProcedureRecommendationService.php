<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\DTOs\Analytics\AgeBandRecommendationData;
use App\DTOs\Analytics\ClientRecommendationData;
use App\Enums\AgeBand;
use App\Models\User;
use App\Services\Analytics\Contracts\PropensityClientInterface;
use App\Services\Client\ClientService;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ProcedureRecommendationService
{
    public function __construct(
        private readonly PropensityClientInterface $propensity,
        private readonly ClientService $clients,
    ) {}

    public function forAgeBand(User $actor, AgeBand $band): AgeBandRecommendationData
    {
        return $this->propensity->forAgeBand($actor->clinic_id, $band)
            ?? throw new NotFoundHttpException;
    }

    public function forClient(User $actor, User $client): ClientRecommendationData
    {
        $this->clients->find($actor, $client);

        return $this->propensity->forClient($actor->clinic_id, $client->id)
            ?? throw new NotFoundHttpException;
    }
}
