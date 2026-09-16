<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class EnsureFeatureStoreToken
{
    private const MISSING_SECRET_ALERT_MINUTES = 5;

    private const MISSING_SECRET_ALERT_KEY = 'feature-store:missing-token-alert';

    /**
     * @throws AuthenticationException
     */
    public function handle(Request $request, Closure $next): Response
    {
        $expected = config('ml.internal_token');

        if (! is_string($expected) || $expected === '') {
            $this->reportMissingSecret($request);

            throw new AuthenticationException;
        }

        $presented = $request->bearerToken();

        if (! is_string($presented) || ! hash_equals($expected, $presented)) {
            Log::warning('Rota interna da feature store recusada: token de serviço inválido.', [
                'ip' => $request->ip(),
            ]);

            throw new AuthenticationException;
        }

        return $next($request);
    }

    private function reportMissingSecret(Request $request): void
    {
        $isFirstInWindow = Cache::add(
            self::MISSING_SECRET_ALERT_KEY,
            true,
            now()->addMinutes(self::MISSING_SECRET_ALERT_MINUTES),
        );

        if (! $isFirstInWindow) {
            return;
        }

        Log::error('Rota interna da feature store recusada: ML_FEATURE_STORE_TOKEN não configurado.', [
            'ip' => $request->ip(),
        ]);
    }
}
