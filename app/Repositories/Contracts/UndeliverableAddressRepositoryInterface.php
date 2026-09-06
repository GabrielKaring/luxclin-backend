<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\UndeliverableAddress;

interface UndeliverableAddressRepositoryInterface
{
    /**
     * Registro que bloqueia o endereço neste instante, ou nulo. Devolve o
     * registro, e não um booleano, porque a classificação e o prazo são o que
     * distingue caixa morta de caixa cheia na hora de registrar a recusa.
     */
    public function blocking(string $address): ?UndeliverableAddress;
}
