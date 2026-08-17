<?php

declare(strict_types=1);

namespace App\DTOs\Auth;

use App\Enums\InvitationContext;
use Carbon\CarbonImmutable;

readonly class InvitationTokenData
{
    public function __construct(
        public string $id,
        public string $userId,
        public InvitationContext $context,
        public CarbonImmutable $expiresAt,
        public ?CarbonImmutable $usedAt,
    ) {}
}
