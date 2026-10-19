<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\InvitationContext;
use App\Repositories\Contracts\InvitationTokenRepositoryInterface;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InvitationTokenRepository implements InvitationTokenRepositoryInterface
{
    private const TABLE = 'invitation_tokens';

    public function store(string $userId, InvitationContext $context, string $token, CarbonInterface $expiresAt): void
    {
        DB::table(self::TABLE)->insert([
            'id' => (string) Str::uuid(),
            'user_id' => $userId,
            'context' => $context->value,
            'token_hash' => self::hash($token),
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

    public function findPendingUserId(string $token, InvitationContext $context, InvitationContext ...$others): ?string
    {
        return $this->pending($token, $context, ...$others)->value('user_id');
    }

    public function consume(string $token, InvitationContext $context, InvitationContext ...$others): ?string
    {
        $contexts = [$context, ...$others];

        $userId = $this->pending($token, ...$contexts)->value('user_id');

        if ($userId === null) {
            return null;
        }

        $marked = $this->pending($token, ...$contexts)->update([
            'used_at' => now(),
            'updated_at' => now(),
        ]);

        return $marked === 0 ? null : $userId;
    }

    public function wasConsumed(string $token, InvitationContext $context): bool
    {
        return DB::table(self::TABLE)
            ->where('token_hash', self::hash($token))
            ->where('context', $context->value)
            ->whereNotNull('used_at')
            ->exists();
    }

    public function lastIssuedAt(string $userId, InvitationContext $context): ?CarbonInterface
    {
        $issuedAt = DB::table(self::TABLE)
            ->where('user_id', $userId)
            ->where('context', $context->value)
            ->max('created_at');

        return $issuedAt === null ? null : Carbon::parse($issuedAt);
    }

    private function pending(string $token, InvitationContext ...$contexts): Builder
    {
        return DB::table(self::TABLE)
            ->where('token_hash', self::hash($token))
            ->whereIn('context', array_map(fn (InvitationContext $c): string => $c->value, $contexts))
            ->whereNull('used_at')
            ->where('expires_at', '>', now());
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
