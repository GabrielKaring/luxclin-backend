<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\InvitationContext;
use App\Repositories\Contracts\InvitationTokenRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InvitationTokenRepository implements InvitationTokenRepositoryInterface
{
    private const TABLE = 'invitation_tokens';

    public function store(string $userId, InvitationContext $context, string $tokenHash, CarbonInterface $expiresAt): void
    {
        DB::table(self::TABLE)->insert([
            'id' => (string) Str::uuid(),
            'user_id' => $userId,
            'context' => $context->value,
            'token_hash' => $tokenHash,
            'expires_at' => $expiresAt,
            'used_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function discardPending(string $userId, InvitationContext $context): void
    {
        DB::table(self::TABLE)
            ->where('user_id', $userId)
            ->where('context', $context->value)
            ->whereNull('used_at')
            ->delete();
    }

    public function hasUsed(string $userId, InvitationContext $context): bool
    {
        return DB::table(self::TABLE)
            ->where('user_id', $userId)
            ->where('context', $context->value)
            ->whereNotNull('used_at')
            ->exists();
    }
}
