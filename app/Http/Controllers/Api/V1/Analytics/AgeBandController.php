<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Analytics;

use App\Enums\AgeBand;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Analytics', 'Recomendação de procedimentos calculada pelo serviço de ML')]
class AgeBandController extends Controller
{
    #[Endpoint('Listar faixas etárias', 'Faixas etárias que recebem recomendação de procedimentos, em ordem crescente')]
    #[Response(['data' => ['18-24', '25-34', '35-44', '45-54', '55-64', '65+']], status: 200)]
    public function __invoke(): JsonResponse
    {
        return response()->json(['data' => AgeBand::recommendableLabels()]);
    }
}
