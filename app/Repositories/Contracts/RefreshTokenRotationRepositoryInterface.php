<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\DTOs\Auth\RefreshTokenRotationData;
use Carbon\CarbonInterface;

interface RefreshTokenRotationRepositoryInterface
{
    public function record(string $consumedRefreshTokenId, string $issuedAccessTokenId): void;

    public function findByRefreshToken(string $refreshTokenId): ?RefreshTokenRotationData;

    public function revokeFamily(string $familyId): void;

    public function pruneRotatedBefore(CarbonInterface $cutoff): void;
}
