<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Repositories\Contracts\TokenRepositoryInterface;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;

class TokenRepository implements TokenRepositoryInterface
{
    public function revokeSession(string $accessTokenId): void
    {
        DB::transaction(function () use ($accessTokenId): void {
            Passport::refreshToken()->newQuery()
                ->where('access_token_id', $accessTokenId)
                ->update(['revoked' => true]);

            Passport::token()->newQuery()
                ->whereKey($accessTokenId)
                ->update(['revoked' => true]);
        });
    }

    public function revokeAllSessions(string $userId): void
    {
        DB::transaction(function () use ($userId): void {
            $accessTokenIds = Passport::token()->newQuery()
                ->where('user_id', $userId)
                ->pluck('id');

            Passport::refreshToken()->newQuery()
                ->whereIn('access_token_id', $accessTokenIds)
                ->update(['revoked' => true]);

            Passport::token()->newQuery()
                ->whereIn('id', $accessTokenIds)
                ->update(['revoked' => true]);
        });
    }
}
