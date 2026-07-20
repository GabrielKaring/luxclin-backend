<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\DataSubjectRequest;
use Illuminate\Database\Eloquent\Collection;

interface DataSubjectRequestRepositoryInterface
{
    public function create(array $data): DataSubjectRequest;

    /**
     * Lista as solicitações de um titular, da mais recente para a mais antiga.
     *
     * @return Collection<int, DataSubjectRequest>
     */
    public function listForClient(string $clientId): Collection;

    /**
     * Marca a solicitação como executada (concluída), registrando quem
     * executou e quando.
     */
    public function markExecuted(DataSubjectRequest $request, string $executedBy): DataSubjectRequest;
}
