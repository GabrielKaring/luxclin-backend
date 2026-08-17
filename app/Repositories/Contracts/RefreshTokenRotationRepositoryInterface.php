<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\DTOs\Auth\RefreshTokenRotationData;
use Carbon\CarbonInterface;

interface RefreshTokenRotationRepositoryInterface
{
    /**
     * Anota que `$consumedRefreshTokenId` foi trocado pelo par que contém
     * `$issuedAccessTokenId`, herdando a família da rotação anterior — ou abrindo uma
     * família nova, quando o token consumido veio direto de um login.
     */
    public function record(string $consumedRefreshTokenId, string $issuedAccessTokenId): void;

    /**
     * A rotação em que este refresh token foi consumido, ou `null` se ele nunca foi
     * trocado. Um token revogado sem rotação registrada morreu por logout, não por
     * reuso — a distinção decide se a reapresentação é roubo ou sessão encerrada.
     */
    public function findByRefreshToken(string $refreshTokenId): ?RefreshTokenRotationData;

    /**
     * Revoga todos os pares de tokens de uma cadeia de rotações, derrubando a sessão
     * comprometida sem tocar nas outras sessões do mesmo usuário.
     */
    public function revokeFamily(string $familyId): void;

    /**
     * Descarta rotações antigas demais para serem reapresentadas. Sem isso a tabela
     * cresceria para sempre, já que as linhas sobrevivem de propósito à revogação dos
     * tokens que descrevem.
     */
    public function pruneRotatedBefore(CarbonInterface $cutoff): void;
}
