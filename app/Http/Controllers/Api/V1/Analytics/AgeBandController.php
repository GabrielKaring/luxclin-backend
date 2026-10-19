<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Analytics;

use App\Enums\AgeBand;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Analytics', 'Recomendação de procedimentos: as faixas etárias que a recebem, a propensão e os próximos procedimentos calculados pelo serviço de ML')]
class AgeBandController extends Controller
{
    #[Endpoint('Listar faixas etárias', 'Faixas etárias que recebem recomendação de procedimentos, em ordem crescente')]
    #[Response(['data' => ['18-24', '25-34', '35-44', '45-54', '55-64', '65+']], status: 200)]
    #[Response(['error' => true, 'code' => 'FORBIDDEN', 'message' => 'Acesso negado.'], status: 403)]
    public function __invoke(): JsonResponse
    {
        return response()->json(['data' => AgeBand::recommendableLabels()]);
    }
}
