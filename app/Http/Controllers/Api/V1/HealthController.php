<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Queue\WorkerHeartbeatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Throwable;

#[Group('Sistema', 'Endpoints de sistema e monitoramento')]
class HealthController extends Controller
{
    #[Endpoint('Health Check', 'Verifica a saúde dos serviços do sistema')]
    #[Response(['status' => 'ok', 'services' => ['database' => 'ok'], 'queue' => ['worker' => 'ok', 'workers_alive' => 1, 'last_heartbeat_at' => '2026-09-03T10:00:00-03:00']], status: 200)]
    public function __invoke(WorkerHeartbeatService $heartbeat): JsonResponse
    {
        $checks = [];

        try {
            DB::connection()->getPdo();
            $checks['database'] = 'ok';
        } catch (Throwable) {
            $checks['database'] = 'error';
        }

        $allOk = ! in_array('error', $checks, true);
        $status = $allOk ? 200 : 503;

        return response()->json([
            'status' => $allOk ? 'ok' : 'degraded',
            'timestamp' => now()->toIso8601String(),
            'services' => $checks,
            'queue' => $this->queue($heartbeat),
        ], $status);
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
