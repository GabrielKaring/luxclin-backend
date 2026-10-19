<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Analytics;

use App\Http\Controllers\Controller;
use App\Http\Requests\Analytics\ShowAgeBandPropensityRequest;
use App\Http\Resources\AgeBandRecommendationResource;
use App\Http\Resources\ClientRecommendationResource;
use App\Models\User;
use App\Services\Analytics\ProcedureRecommendationService;
use Illuminate\Http\Request;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Analytics', 'Recomendação de procedimentos: as faixas etárias que a recebem, a propensão e os próximos procedimentos calculados pelo serviço de ML')]
class ProcedurePropensityController extends Controller
{
    public function __construct(
        private readonly ProcedureRecommendationService $recommendations,
    ) {}

    #[Endpoint('Propensão por faixa etária', 'Procedimentos mais prováveis para a faixa etária na clínica autenticada, em ordem de propensão. low_confidence indica amostra pequena na faixa')]
    #[Response(['data' => [
        'age_band' => '25-34',
        'feature_date' => '2026-09-27',
        'feature_version' => 'v2',
        'model_version' => 'age-band-popularity-0.1.0',
        'low_confidence' => false,
        'recommendations' => [
            [
                'procedure_id' => '01900000-0000-7000-8000-000000000020',
                'procedure_name' => 'Limpeza de pele',
                'propensity_score' => 0.4231,
                'evidence' => [
                    'share_percent' => 42.3,
                    'sample_size' => 52,
                    'summary' => '42.3% das 52 pacientes de 25-34 anos nesta clínica realizaram Limpeza de pele.',
                ],
            ],
        ],
    ]], status: 200)]
    #[Response(['error' => true, 'code' => 'FORBIDDEN', 'message' => 'Acesso negado.'], status: 403)]
    #[Response(['error' => true, 'code' => 'NOT_FOUND', 'message' => 'Recurso não encontrado.'], status: 404)]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => 'Os dados fornecidos são inválidos.', 'details' => ['age_band' => ['A faixa etária informada não recebe recomendação.']]], status: 422)]
    #[Response(['error' => true, 'code' => 'SERVICE_UNAVAILABLE', 'message' => 'O serviço de recomendação está indisponível. Tente novamente em instantes.'], status: 503)]
    public function byAgeBand(ShowAgeBandPropensityRequest $request): AgeBandRecommendationResource
    {
        return new AgeBandRecommendationResource(
            $this->recommendations->forAgeBand($request->user(), $request->ageBand())
        );
    }

    #[Endpoint('Propensão por paciente', 'Procedimentos mais prováveis para o paciente da clínica autenticada, em ordem de propensão. age_band é nula quando nenhuma faixa foi servida: com idade desconhecida (missing_age) ou faixa sem amostra mínima, a lista vem do agregado geral da clínica com low_confidence; abaixo da idade mínima (below_minimum_age), a lista vem vazia')]
    #[Response(['data' => [
        'client_id' => '01900000-0000-7000-8000-000000000010',
        'feature_date' => '2026-09-27',
        'feature_version' => 'v2',
        'model_version' => 'age-band-popularity-0.1.0',
        'age_band' => '25-34',
        'missing_age' => false,
        'below_minimum_age' => false,
        'low_confidence' => false,
        'recommendations' => [
            [
                'procedure_id' => '01900000-0000-7000-8000-000000000020',
                'procedure_name' => 'Limpeza de pele',
                'propensity_score' => 0.4231,
                'evidence' => [
                    'share_percent' => 42.3,
                    'sample_size' => 52,
                    'summary' => '42.3% das 52 pacientes de 25-34 anos nesta clínica realizaram Limpeza de pele.',
                ],
            ],
        ],
    ]], status: 200)]
    #[Response(['error' => true, 'code' => 'FORBIDDEN', 'message' => 'Acesso negado.'], status: 403)]
    #[Response(['error' => true, 'code' => 'NOT_FOUND', 'message' => 'Recurso não encontrado.'], status: 404)]
    #[Response(['error' => true, 'code' => 'SERVICE_UNAVAILABLE', 'message' => 'O serviço de recomendação está indisponível. Tente novamente em instantes.'], status: 503)]
    public function byClient(Request $request, User $client): ClientRecommendationResource
    {
        return new ClientRecommendationResource(
            $this->recommendations->forClient($request->user(), $client)
        );
    }
}
