<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Financial;

use App\Http\Controllers\Controller;
use App\Http\Requests\Financial\CloseCommissionRequest;
use App\Http\Requests\Financial\IndexCommissionRequest;
use App\Http\Requests\Financial\SummaryCommissionRequest;
use App\Http\Resources\CommissionResource;
use App\Models\User;
use App\Services\Financial\CommissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Financeiro', 'Endpoints do módulo financeiro')]
class CommissionController extends Controller
{
    public function __construct(
        private readonly CommissionService $commissionService,
    ) {}

    #[Endpoint('Listar comissões', 'Lista comissões com filtro por profissional e período (mês corrente por padrão). Quem não tem financial.view-reports recebe sempre apenas as próprias comissões')]
    #[Response(['data' => [], 'meta' => ['period' => 'YYYY-MM', 'total_amount' => 0.0, 'commissions_count' => 0, 'period_status' => 'open', 'paid_at' => null, 'uses_commission' => true]], status: 200)]
    public function index(IndexCommissionRequest $request): AnonymousResourceCollection
    {
        /** @var User $actor */
        $actor = $request->user();

        $extract = $this->commissionService->list(
            actor: $actor,
            professionalId: $request->validated('professional_id'),
            period: $request->validated('period'),
        );

        return CommissionResource::collection($extract->commissions)
            ->additional(['meta' => $extract->totals]);
    }

    #[Endpoint('Resumo financeiro', 'Retorna faturamento bruto, comissões (total, pagas e em aberto) e lucro líquido do período. Com professional_id, o resumo inteiro descreve apenas aquele profissional. Na clínica que não trabalha com comissão, o mês com comissão gravada antes de desligar o recurso (contada na clínica inteira, sem o filtro de profissional) traz os totais reais e o lucro líquido desconta o total de comissões; nos demais meses, os totais de comissão saem zero e o lucro líquido é igual ao faturamento bruto. uses_commission é sempre a configuração da clínica')]
    #[Response(['data' => ['period' => 'YYYY-MM', 'gross_revenue' => 0.0, 'total_commissions' => 0.0, 'paid_commissions' => 0.0, 'open_commissions' => 0.0, 'net_profit' => 0.0, 'uses_commission' => true]], status: 200)]
    public function summary(SummaryCommissionRequest $request): JsonResponse
    {
        $summary = $this->commissionService->getSummary(
            clinicId: $request->user()->clinic_id,
            period: $request->validated('period'),
            professionalId: $request->validated('professional_id'),
        );

        return response()->json(['data' => $summary]);
    }

    #[Endpoint('Fechar período', 'Marca como pagas apenas as comissões ainda em aberto do período, de forma irreversível; as já pagas não são alteradas, então um período pode ser fechado mais de uma vez conforme recebe novos lançamentos. Recusa com 422 quando a clínica não trabalha com comissão ou quando o período não tem nenhuma comissão em aberto.')]
    #[Response(['data' => ['total_commissions' => 0, 'total_amount' => 0.0, 'professionals_count' => 0]], status: 200)]
    #[Response([
        'error' => true,
        'code' => 'VALIDATION_ERROR',
        'message' => 'Os dados fornecidos são inválidos.',
        'details' => ['period' => ['Esta clínica não trabalha com comissão.']],
    ], status: 422)]
    public function close(CloseCommissionRequest $request): JsonResponse
    {
        $result = $this->commissionService->closePeriod(
            clinicId: $request->user()->clinic_id,
            period: $request->validated('period'),
        );

        return response()->json(['data' => $result]);
    }
}
