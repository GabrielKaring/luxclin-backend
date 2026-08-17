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

        // As colunas espelham o `char(80)` das tabelas do Passport, que o Postgres devolve
        // preenchido com espaços. O SQL ignora esses brancos ao comparar; o PHP não.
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
        DB::table(self::TABLE)->where('rotated_at', '<', $cutoff)->delete();
    }

    /**
     * A cadeia é reconstruída de trás para frente: o refresh token apresentado acompanha
     * um access token, e esse access token foi emitido por alguma rotação anterior. A
     * linha daquela rotação carrega a família. Sem rotação anterior, o token nasceu de um
     * login e começa uma família nova.
     */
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
