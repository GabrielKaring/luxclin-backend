<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\Procedure;

interface ProcedureRepositoryInterface
{
    /**
     * Busca um procedimento ativo da clínica, ou null se inexistente/inativo.
     */
    public function findActiveForClinic(string $clinicId, string $id): ?Procedure;
}
