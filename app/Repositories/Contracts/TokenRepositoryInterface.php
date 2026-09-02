<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use Carbon\CarbonInterface;

interface TokenRepositoryInterface
{
    public function revokeSession(string $accessTokenId): void;

    public function revokeAllSessions(string $userId): void;

    public function purgeExpiredBefore(CarbonInterface $cutoff): void;
}
