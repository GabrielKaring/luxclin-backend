<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Services\Auth\SetupTourService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\ResponseField;

#[Group('Autenticação', 'Endpoints de autenticação via OAuth2 Proxy')]
class SetupTourController extends Controller
{
    public function __construct(
        private readonly SetupTourService $setupTour,
    ) {}

    #[Endpoint('Concluir o tour de configuração', 'Marca o tour de configuração como concluído pelo usuário autenticado. Só a primeira chamada grava; as seguintes devolvem a mesma data. Responde também com o teste gratuito vencido ou o primeiro acesso incompleto.')]
    #[Response(['data' => ['setup_tour_completed_at' => '2026-10-08T14:05:00.000000Z']], status: 200)]
    #[ResponseField('data.setup_tour_completed_at', 'string', 'Quando o usuário concluiu o tour pela primeira vez, ISO 8601 UTC')]
    public function complete(Request $request): JsonResponse
    {
        return response()->json([
            'data' => ['setup_tour_completed_at' => $this->setupTour->complete($request->user())->toISOString()],
        ]);
    }
}
