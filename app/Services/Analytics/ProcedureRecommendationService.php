<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\DTOs\Analytics\AgeBandRecommendationData;
use App\Enums\AgeBand;
use App\Models\User;
use App\Services\Analytics\Contracts\PropensityClientInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ProcedureRecommendationService
{
    public function __construct(
        private readonly PropensityClientInterface $propensity,
    ) {}

    public function forAgeBand(User $actor, AgeBand $band): AgeBandRecommendationData
    {
        return $this->propensity->forAgeBand($actor->clinic_id, $band)
            ?? throw new NotFoundHttpException;
    }
}
