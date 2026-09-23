<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Repositories\Contracts\TokenRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;

class TokenRepository implements TokenRepositoryInterface
{
    private const PURGE_BATCH_SIZE = 500;

    private const PURGE_MAX_BATCHES_PER_TABLE = 10;

    public function listSessions(string $userId): array
    {
        return Passport::token()->newQuery()
            ->where('user_id', $userId)
            ->where('revoked', false)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderByDesc('created_at')
            ->get(['id', 'name', 'created_at', 'expires_at'])
            ->map(fn ($token): array => [
                'id' => (string) $token->id,
                'name' => $token->name,
                'created_at' => $token->created_at,
                'expires_at' => $token->expires_at,
            ])
            ->all();
    }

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

    public function purgeExpiredBefore(CarbonInterface $cutoff): void
    {
        $this->deleteExpired(Passport::token(), $cutoff);
        $this->deleteExpired(Passport::refreshToken(), $cutoff);
        $this->deleteExpired(Passport::authCode(), $cutoff);
        $this->deleteExpired(Passport::deviceCode(), $cutoff);
    }

    private function deleteExpired(Model $model, CarbonInterface $cutoff): void
    {
        for ($batch = 0; $batch < self::PURGE_MAX_BATCHES_PER_TABLE; $batch++) {
            $ids = $model->newQuery()
                ->whereNotNull('expires_at')
                ->where('expires_at', '<', $cutoff)
                ->limit(self::PURGE_BATCH_SIZE)
                ->pluck($model->getKeyName());

            if ($ids->isEmpty()) {
                return;
            }

            $model->newQuery()->whereKey($ids)->delete();

            if ($ids->count() < self::PURGE_BATCH_SIZE) {
                return;
            }
        }
    }
}
