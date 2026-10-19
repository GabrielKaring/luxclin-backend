<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use Carbon\CarbonInterface;

interface TokenRepositoryInterface
{
    /**
     * @return list<array{id: string, name: string|null, created_at: CarbonInterface|null, expires_at: CarbonInterface|null}>
     */
    public function listSessions(string $userId): array;

    public function revokeSession(string $accessTokenId): void;

    public function revokeAllSessions(string $userId): void;

    public function purgeExpiredBefore(CarbonInterface $cutoff): void;
}
