<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Auth\OAuthCleanupSignal;
use App\Services\Health\HealthCheckService;
use App\Services\Queue\WorkerHeartbeatService;
use Illuminate\Http\JsonResponse;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Sistema', 'Endpoints de sistema e monitoramento')]
class HealthController extends Controller
{
    private const EXAMPLE_TIMESTAMP = '2026-09-03T10:00:00-03:00';

    #[Endpoint('Health Check', 'Verifica a saúde dos serviços do sistema. Banco ou Redis fora devolvem 503; storage fora mantém 200 com status degraded.')]
    #[Response([
        'status' => 'ok',
        'timestamp' => self::EXAMPLE_TIMESTAMP,
        'services' => ['database' => 'ok', 'redis' => 'ok', 'storage' => 'ok'],
        'queue' => ['worker' => 'ok', 'workers_alive' => 1, 'last_heartbeat_at' => self::EXAMPLE_TIMESTAMP],
        'oauth_cleanup' => ['consecutive_failures' => 0, 'failing_since' => null],
    ], status: 200, description: 'Todos os serviços respondendo')]
    #[Response([
        'status' => 'degraded',
        'timestamp' => self::EXAMPLE_TIMESTAMP,
        'services' => ['database' => 'ok', 'redis' => 'ok', 'storage' => 'error'],
        'queue' => ['worker' => 'ok', 'workers_alive' => 1, 'last_heartbeat_at' => self::EXAMPLE_TIMESTAMP],
        'oauth_cleanup' => ['consecutive_failures' => 0, 'failing_since' => null],
    ], status: 200, description: 'Storage fora')]
    #[Response([
        'status' => 'unavailable',
        'timestamp' => self::EXAMPLE_TIMESTAMP,
        'services' => ['database' => 'ok', 'redis' => 'error', 'storage' => 'ok'],
        'queue' => ['worker' => 'unknown', 'workers_alive' => 0, 'last_heartbeat_at' => null],
        'oauth_cleanup' => ['consecutive_failures' => null, 'failing_since' => null],
    ], status: 503, description: 'Banco ou Redis fora')]
    public function __invoke(
        HealthCheckService $health,
        WorkerHeartbeatService $heartbeat,
        OAuthCleanupSignal $cleanupSignal,
    ): JsonResponse {
        $report = $health->check();

        return response()->json([
            'status' => $report->status->value,
            'timestamp' => now()->toIso8601String(),
            'services' => $report->services,
            'queue' => $this->queue($heartbeat),
            'oauth_cleanup' => $this->oauthCleanup($cleanupSignal),
        ], $report->status->httpStatus());
    }

    /**
     * Também informativo, fora de `services`: faxina parada não é indisponibilidade, e a
     * falha dela é capturada de propósito para não custar a renovação de quem está logando.
     *
     * @return array{consecutive_failures: int|null, failing_since: string|null}
     */
    private function oauthCleanup(OAuthCleanupSignal $signal): array
    {
        $snapshot = $signal->snapshot();

        return [
            'consecutive_failures' => $snapshot->consecutiveFailures,
            'failing_since' => $snapshot->failingSince?->toIso8601String(),
        ];
    }

    private function queue(WorkerHeartbeatService $heartbeat): array
    {
        $snapshot = $heartbeat->snapshot();

        return [
            'worker' => $snapshot->state->value,
            'workers_alive' => $snapshot->workersAlive,
            'last_heartbeat_at' => $snapshot->lastBeatAt?->toIso8601String(),
        ];
    }
}
