<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group("Sistema", "Endpoints de sistema e monitoramento")]
class HealthController extends Controller
{
    #[Endpoint("Health Check", "Verifica a saúde dos serviços do sistema")]
    #[Response(['status' => 'ok', 'services' => ['database' => 'ok']], status: 200)]
    public function __invoke(): JsonResponse
    {
        $checks = [];

        try {
            DB::connection()->getPdo();
            $checks['database'] = 'ok';
        } catch (\Throwable) {
            $checks['database'] = 'error';
        }

        $allOk  = ! in_array('error', $checks, true);
        $status = $allOk ? 200 : 503;

        return response()->json([
            'status'    => $allOk ? 'ok' : 'degraded',
            'timestamp' => now()->toIso8601String(),
            'services'  => $checks,
        ], $status);
    }
}
