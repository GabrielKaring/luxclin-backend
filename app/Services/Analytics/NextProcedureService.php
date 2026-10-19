<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\DTOs\Analytics\PatientNextProcedureData;
use App\DTOs\Analytics\ProcedureRulesData;
use App\Enums\AgeBand;
use App\Models\User;
use App\Services\Analytics\Contracts\NextProcedureClientInterface;
use App\Services\Client\ClientService;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class NextProcedureService
{
    public function __construct(
        private readonly NextProcedureClientInterface $nextProcedures,
        private readonly ClientService $clients,
    ) {}

    public function forProcedure(User $actor, string $procedureId, AgeBand $band): ProcedureRulesData
    {
        return $this->nextProcedures->forProcedure($actor->clinic_id, $procedureId, $band)
            ?? throw new NotFoundHttpException;
    }

    public function forClient(User $actor, User $client): PatientNextProcedureData
    {
        $this->clients->find($actor, $client);

        return $this->nextProcedures->forClient($actor->clinic_id, $client->id)
            ?? throw new NotFoundHttpException;
    }
}
