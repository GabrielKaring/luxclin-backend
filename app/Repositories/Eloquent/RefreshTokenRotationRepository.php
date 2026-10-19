<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\DTOs\Auth\RefreshTokenRotationData;
use App\Repositories\Contracts\RefreshTokenRotationRepositoryInterface;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;

class RefreshTokenRotationRepository implements RefreshTokenRotationRepositoryInterface
{
    private const TABLE = 'oauth_refresh_token_rotations';

    private const PRUNE_BATCH_SIZE = 500;

    private const PRUNE_MAX_BATCHES = 10;

    public function record(string $consumedRefreshTokenId, string $issuedAccessTokenId): void
    {
        DB::table(self::TABLE)->insert([
            'refresh_token_id' => $consumedRefreshTokenId,
            'family_id' => $this->familyOf($consumedRefreshTokenId) ?? (string) Str::uuid(),
            'access_token_id' => $issuedAccessTokenId,
            'rotated_at' => now(),
        ]);
    }

    public function findByRefreshToken(string $refreshTokenId): ?RefreshTokenRotationData
    {
        $row = DB::table(self::TABLE)->where('refresh_token_id', $refreshTokenId)->first();

        if ($row === null) {
            return null;
        }

        return new RefreshTokenRotationData(
            refreshTokenId: rtrim($row->refresh_token_id),
            familyId: $row->family_id,
            accessTokenId: rtrim($row->access_token_id),
            rotatedAt: CarbonImmutable::parse($row->rotated_at),
        );
    }

    public function revokeFamily(string $familyId): void
    {
        DB::transaction(function () use ($familyId): void {
            $accessTokenIds = DB::table(self::TABLE)
                ->where('family_id', $familyId)
                ->pluck('access_token_id');

            Passport::refreshToken()->newQuery()
                ->whereIn('access_token_id', $accessTokenIds)
                ->update(['revoked' => true]);

            Passport::token()->newQuery()
                ->whereIn('id', $accessTokenIds)
                ->update(['revoked' => true]);
        });
    }

    public function pruneRotatedBefore(CarbonInterface $cutoff): void
    {
        for ($batch = 0; $batch < self::PRUNE_MAX_BATCHES; $batch++) {
            $ids = DB::table(self::TABLE)
                ->where('rotated_at', '<', $cutoff)
                ->limit(self::PRUNE_BATCH_SIZE)
                ->pluck('refresh_token_id');

            if ($ids->isEmpty()) {
                return;
            }

            DB::table(self::TABLE)->whereIn('refresh_token_id', $ids)->delete();

            if ($ids->count() < self::PRUNE_BATCH_SIZE) {
                return;
            }
        }
    }

    private function familyOf(string $refreshTokenId): ?string
    {
        $issuingAccessTokenId = Passport::refreshToken()->newQuery()
            ->whereKey($refreshTokenId)
            ->value('access_token_id');

        if ($issuingAccessTokenId === null) {
            return null;
        }

        return DB::table(self::TABLE)
            ->where('access_token_id', $issuingAccessTokenId)
            ->value('family_id');
    }
}
