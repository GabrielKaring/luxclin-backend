<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Analytics;

use App\Http\Controllers\Controller;
use App\Http\Requests\Analytics\ShowProcedureRulesRequest;
use App\Http\Resources\PatientNextProcedureResource;
use App\Http\Resources\ProcedureRulesResource;
use App\Models\User;
use App\Services\Analytics\NextProcedureService;
use Illuminate\Http\Request;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Analytics', 'Recomendação de procedimentos: as faixas etárias que a recebem, a propensão e os próximos procedimentos calculados pelo serviço de ML')]
class NextProcedureController extends Controller
{
    public function __construct(
        private readonly NextProcedureService $nextProcedures,
    ) {}

    #[Endpoint('Próximos procedimentos por coorte', 'Procedimentos que as pacientes da faixa etária costumam fazer depois do procedimento informado, na clínica autenticada, em ordem de confiança, com a janela típica em dias. age_band é nula e low_confidence verdadeiro quando a faixa não tem sequência e a resposta vem do geral da clínica; cohort_size é nulo quando a coorte fica abaixo do piso de divulgação')]
    #[Response(['data' => [
        'procedure_id' => '01900000-0000-7000-8000-000000000020',
        'procedure_name' => 'Limpeza de pele',
        'age_band' => '25-34',
        'feature_date' => '2026-09-27',
        'feature_version' => 'v3',
        'model_version' => 'age-band-sequence-0.3.0',
        'horizon_days' => 180,
        'cohort_size' => 24,
        'low_confidence' => false,
        'rules' => [
            [
                'procedure_id' => '01900000-0000-7000-8000-000000000021',
                'procedure_name' => 'Peeling',
                'support_count' => 10,
                'confidence' => 0.4167,
                'lift' => 1.6,
                'days_p25' => 21.5,
                'days_median' => 30.5,
                'days_p75' => 45.5,
                'evidence' => [
                    'share_percent' => 41.7,
                    'sample_size' => 24,
                    'summary' => 'De 24 pacientes de 25-34 anos que fizeram Limpeza de pele nesta clínica e voltaram, 41.7% fizeram Peeling no atendimento seguinte, em cerca de 31 dias.',
                ],
            ],
        ],
    ]], status: 200)]
    #[Response(['error' => true, 'code' => 'FORBIDDEN', 'message' => 'Acesso negado.'], status: 403)]
    #[Response(['error' => true, 'code' => 'NOT_FOUND', 'message' => 'Recurso não encontrado.'], status: 404)]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => 'Os dados fornecidos são inválidos.', 'details' => ['procedure_id' => ['O registro informado não pertence à sua clínica.']]], status: 422)]
    #[Response(['error' => true, 'code' => 'SERVICE_UNAVAILABLE', 'message' => 'O serviço de recomendação está indisponível. Tente novamente em instantes.'], status: 503)]
    public function byProcedure(ShowProcedureRulesRequest $request): ProcedureRulesResource
    {
        return new ProcedureRulesResource(
            $this->nextProcedures->forProcedure($request->user(), $request->procedureId(), $request->ageBand())
        );
    }

    #[Endpoint('Próximos procedimentos por paciente', 'Procedimentos que a coorte da paciente costuma fazer depois do último procedimento dela, com as datas esperadas e window_status (upcoming, open ou overdue) em relação à data de corte. age_band de cada sugestão é a faixa da coorte que a sustenta, nula quando ela vem do geral da clínica, e low_confidence fica verdadeiro quando ao menos uma vem do geral. last_procedure é nulo sem histórico, e então suggestions vem vazia; abaixo da idade mínima (below_minimum_age), suggestions também vem vazia')]
    #[Response(['data' => [
        'client_id' => '01900000-0000-7000-8000-000000000010',
        'feature_date' => '2026-09-27',
        'feature_version' => 'v3',
        'model_version' => 'age-band-sequence-0.3.0',
        'age_band' => '25-34',
        'missing_age' => false,
        'below_minimum_age' => false,
        'low_confidence' => true,
        'last_procedure' => [
            'procedure_id' => '01900000-0000-7000-8000-000000000020',
            'procedure_name' => 'Limpeza de pele',
            'days_since' => 25,
        ],
        'suggestions' => [
            [
                'procedure_id' => '01900000-0000-7000-8000-000000000021',
                'procedure_name' => 'Peeling',
                'confidence' => 0.4167,
                'lift' => 1.6,
                'expected_from' => '2026-09-24',
                'expected_on' => '2026-10-03',
                'expected_to' => '2026-10-18',
                'window_status' => 'open',
                'age_band' => '25-34',
                'evidence' => [
                    'share_percent' => 41.7,
                    'sample_size' => 24,
                    'summary' => 'De 24 pacientes de 25-34 anos que fizeram Limpeza de pele nesta clínica e voltaram, 41.7% fizeram Peeling no atendimento seguinte, em cerca de 31 dias.',
                ],
            ],
            [
                'procedure_id' => '01900000-0000-7000-8000-000000000022',
                'procedure_name' => 'Microagulhamento',
                'confidence' => 0.2,
                'lift' => 1.3,
                'expected_from' => '2026-10-12',
                'expected_on' => '2026-10-27',
                'expected_to' => '2026-11-11',
                'window_status' => 'upcoming',
                'age_band' => null,
                'evidence' => [
                    'share_percent' => 20.0,
                    'sample_size' => 120,
                    'summary' => 'De 120 pacientes atendidas que fizeram Limpeza de pele nesta clínica e voltaram, 20.0% fizeram Microagulhamento no atendimento seguinte, em cerca de 55 dias.',
                ],
            ],
        ],
    ]], status: 200)]
    #[Response(['error' => true, 'code' => 'FORBIDDEN', 'message' => 'Acesso negado.'], status: 403)]
    #[Response(['error' => true, 'code' => 'NOT_FOUND', 'message' => 'Recurso não encontrado.'], status: 404)]
    #[Response(['error' => true, 'code' => 'SERVICE_UNAVAILABLE', 'message' => 'O serviço de recomendação está indisponível. Tente novamente em instantes.'], status: 503)]
    public function byClient(Request $request, User $client): PatientNextProcedureResource
    {
        return new PatientNextProcedureResource(
            $this->nextProcedures->forClient($request->user(), $client)
        );
    }
}
