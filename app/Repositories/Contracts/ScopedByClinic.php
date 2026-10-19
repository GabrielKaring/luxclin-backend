<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

/**
 * Contrato dos repositórios cujo recurso é isolado por clínica e pode ser
 * referenciado na validação de entrada (ver App\Rules\BelongsToClinic).
 */
interface ScopedByClinic
{
    /**
     * Indica se o registro existe, não está removido e pertence à clínica.
     */
    public function existsInClinic(string $id, string $clinicId): bool;
}
