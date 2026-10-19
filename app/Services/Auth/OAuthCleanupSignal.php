<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\DTOs\Auth\OAuthCleanupSignalData;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class OAuthCleanupSignal
{
    private const COUNT_KEY = 'auth:oauth:cleanup:failures';

    private const SINCE_KEY = 'auth:oauth:cleanup:failing-since';

    private const RETENTION_DAYS = 7;

    public function recordFailure(): void
    {
        $expiration = now()->addDays(self::RETENTION_DAYS);

        Cache::add(self::SINCE_KEY, CarbonImmutable::now()->toIso8601String(), $expiration);
        Cache::add(self::COUNT_KEY, 0, $expiration);
        Cache::increment(self::COUNT_KEY);
    }

    public function recordSuccess(): void
    {
        Cache::forget(self::COUNT_KEY);
        Cache::forget(self::SINCE_KEY);
    }

    public function snapshot(): OAuthCleanupSignalData
    {
        try {
            $since = Cache::get(self::SINCE_KEY);

            return new OAuthCleanupSignalData(
                (int) Cache::get(self::COUNT_KEY, 0),
                is_string($since) ? CarbonImmutable::parse($since) : null,
            );
        } catch (Throwable $e) {
            Log::warning('Não foi possível ler o sinal de faxina do OAuth.', [
                'exception' => $e->getMessage(),
            ]);

            return new OAuthCleanupSignalData(null, null);
        }
    }
}
