<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Enums\InvitationContext;
use Carbon\CarbonInterface;

interface InvitationTokenRepositoryInterface
{
    public function store(string $userId, InvitationContext $context, string $tokenHash, CarbonInterface $expiresAt): void;

    public function discardPending(string $userId, InvitationContext $context): void;

    public function hasUsed(string $userId, InvitationContext $context): bool;
}
