<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Dashboard\DashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Painel', 'Indicadores consolidados da operação da clínica')]
class DashboardController extends Controller
{
    public function __construct(
        private readonly DashboardService $dashboard,
    ) {}

    #[Endpoint('Painel administrativo', 'Indicadores do dia da clínica autenticada, no fuso da própria clínica. O total soma todos os status, inclusive cancelados e faltas; by_status traz todos os casos, zerados quando não houve ocorrência')]
    #[Response(['data' => [
        'today' => [
            'date' => '2026-08-28',
            'total' => 7,
            'by_status' => [
                'pending' => 1,
                'confirmed' => 3,
                'in_progress' => 0,
                'completed' => 2,
                'cancelled' => 1,
                'no_show' => 0,
            ],
        ],
    ]], status: 200)]
    public function __invoke(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->dashboard->overview($request->user()),
        ]);
    }
}
