<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\DTOs\Auth\InvitationTokenData;
use App\Enums\InvitationContext;
use Carbon\CarbonInterface;

interface InvitationTokenRepositoryInterface
{
    public function store(string $userId, InvitationContext $context, string $tokenHash, CarbonInterface $expiresAt): void;

    public function findByHash(string $tokenHash, InvitationContext $context): ?InvitationTokenData;

    public function markUsed(string $id, CarbonInterface $usedAt): void;

    public function discardPending(string $userId, InvitationContext $context): void;

    public function hasPending(string $userId, InvitationContext $context, CarbonInterface $now): bool;

    public function hasUsed(string $userId, InvitationContext $context): bool;
}
