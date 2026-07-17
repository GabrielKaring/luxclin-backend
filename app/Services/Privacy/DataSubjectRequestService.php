<?php

declare(strict_types=1);

namespace App\Services\Privacy;

use App\Models\DataSubjectRequest;
use App\Models\User;
use App\Repositories\Contracts\DataSubjectRequestRepositoryInterface;

class DataSubjectRequestService
{
    public function __construct(
        private readonly DataSubjectRequestRepositoryInterface $requests,
    ) {}

    /**
     * Registra a solicitação do titular sobre os próprios prontuários. A
     * execução (exportação ou anonimização) é feita depois por admin/owner.
     *
     * @param  array{type: string}  $data
     */
    public function createForClient(User $client, array $data): DataSubjectRequest
    {
        return $this->requests->create([
            'clinic_id' => $client->clinic_id,
            'client_id' => $client->id,
            'type' => $data['type'],
            'status' => DataSubjectRequest::STATUS_PENDING,
        ]);
    }
}
