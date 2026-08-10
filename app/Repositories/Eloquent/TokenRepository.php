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
}
