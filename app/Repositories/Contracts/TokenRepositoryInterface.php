<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

interface TokenRepositoryInterface
{
    /**
     * Revoga o access token informado e o refresh token emitido com ele, encerrando
     * uma única sessão. Os tokens do OAuth são por usuário, não por clínica, e a
     * chamada só alcança o par que veio na requisição autenticada.
     */
    public function revokeSession(string $accessTokenId): void;
}
