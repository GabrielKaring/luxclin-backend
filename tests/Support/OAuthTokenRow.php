<?php

declare(strict_types=1);

namespace Tests\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class OAuthTokenRow
{
    /** @var list<string> */
    public const TABLES = [
        'oauth_access_tokens',
        'oauth_refresh_tokens',
        'oauth_auth_codes',
        'oauth_device_codes',
    ];

    /** @return array<string, mixed> */
    public static function attributes(string $table, string $id, ?CarbonInterface $expiresAt, bool $revoked = false): array
    {
        $shared = ['id' => $id, 'revoked' => $revoked, 'expires_at' => $expiresAt];
        $owner = ['user_id' => (string) Str::uuid(), 'client_id' => (string) Str::uuid(), 'scopes' => '[]'];

        return match ($table) {
            'oauth_access_tokens' => [...$shared, ...$owner, 'name' => null, 'created_at' => now(), 'updated_at' => now()],
            'oauth_refresh_tokens' => [...$shared, 'access_token_id' => $id],
            'oauth_auth_codes' => [...$shared, ...$owner],
            'oauth_device_codes' => [...$shared, ...$owner, 'user_code' => substr(md5($id), 0, 8), 'user_approved_at' => null, 'last_polled_at' => null],
        };
    }

    public static function insert(string $table, string $id, ?CarbonInterface $expiresAt, bool $revoked = false): void
    {
        DB::table($table)->insert(self::attributes($table, $id, $expiresAt, $revoked));
    }

    public static function exists(string $table, string $id): bool
    {
        return DB::table($table)->where('id', $id)->exists();
    }

    /** @return list<string> */
    public static function remainingIds(string $table): array
    {
        return DB::table($table)->pluck('id')->map(fn (string $id): string => rtrim($id))->sort()->values()->all();
    }
}
