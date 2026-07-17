<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\DataSubjectRequest;

interface DataSubjectRequestRepositoryInterface
{
    public function create(array $data): DataSubjectRequest;

    /**
     * Marca a solicitação como executada (concluída), registrando quem
     * executou e quando.
     */
    public function markExecuted(DataSubjectRequest $request, string $executedBy): DataSubjectRequest;
}
