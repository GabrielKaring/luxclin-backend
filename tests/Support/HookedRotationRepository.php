<?php

declare(strict_types=1);

namespace Tests\Support;

use App\DTOs\Auth\RefreshTokenRotationData;
use App\Repositories\Contracts\RefreshTokenRotationRepositoryInterface;
use Carbon\CarbonInterface;
use Closure;

/**
 * Rotação real com um gancho antes de gravar a rotação — o instante em que o grant já revogou o
 * token apresentado e a herança de família ainda não o consultou — e outro antes da poda.
 */
final class HookedRotationRepository implements RefreshTokenRotationRepositoryInterface
{
    public function __construct(
        private readonly RefreshTokenRotationRepositoryInterface $inner,
        private readonly ?Closure $beforeRecord = null,
        private readonly ?Closure $beforePrune = null,
    ) {}

    public function record(string $consumedRefreshTokenId, string $issuedAccessTokenId): void
    {
        if ($this->beforeRecord !== null) {
            ($this->beforeRecord)();
        }

        $this->inner->record($consumedRefreshTokenId, $issuedAccessTokenId);
    }

    public function findByRefreshToken(string $refreshTokenId): ?RefreshTokenRotationData
    {
        return $this->inner->findByRefreshToken($refreshTokenId);
    }

    public function revokeFamily(string $familyId): void
    {
        $this->inner->revokeFamily($familyId);
    }

    public function pruneRotatedBefore(CarbonInterface $cutoff): void
    {
        if ($this->beforePrune !== null) {
            ($this->beforePrune)();
        }

        $this->inner->pruneRotatedBefore($cutoff);
    }
}
