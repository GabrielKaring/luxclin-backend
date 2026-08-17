<?php

declare(strict_types=1);

namespace App\DTOs\Auth;

use Carbon\CarbonImmutable;

readonly class RefreshTokenRotationData
{
    public function __construct(
        public string $refreshTokenId,
        public string $familyId,
        public string $accessTokenId,
        public CarbonImmutable $rotatedAt,
    ) {}
}
