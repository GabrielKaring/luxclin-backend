<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Enums\InvitationContext;
use Carbon\CarbonInterface;

interface InvitationTokenRepositoryInterface
{
    public function store(string $userId, InvitationContext $context, string $token, CarbonInterface $expiresAt): void;

    public function discardPending(string $userId, InvitationContext $context): void;

    public function findPendingUserId(string $token, InvitationContext $context, InvitationContext ...$others): ?string;

    public function consume(string $token, InvitationContext $context, InvitationContext ...$others): ?string;

    public function wasConsumed(string $token, InvitationContext $context): bool;

    public function lastIssuedAt(string $userId, InvitationContext $context): ?CarbonInterface;
}
