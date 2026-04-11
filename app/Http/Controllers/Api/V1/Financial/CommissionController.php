<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Financial;

use App\Http\Controllers\Controller;
use App\Models\Commission;
use App\Services\Financial\CommissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group("Financeiro", "Endpoints do módulo financeiro de comissões")]
class CommissionController extends Controller
{
    public function __construct(
        private readonly CommissionService $commissionService,
    ) {
    }

    #[Endpoint("Listar comissões", "Lista comissões com filtro por profissional e período")]
    #[Response(['data' => []], status: 200)]
    public function index(Request $request): JsonResponse
    {
        $query = Commission::with(['professional:id,name', 'procedure:id,name', 'appointment:id,starts_at']);

        if ($professionalId = $request->query('professional_id')) {
            $query->where('professional_id', $professionalId);
        }

        if ($period = $request->query('period')) {
            $query->where('period', $period);
        }

        $commissions = $query->orderByDesc('created_at')->paginate(20);

        return response()->json(['data' => $commissions]);
    }

    #[Endpoint("Resumo financeiro", "Retorna faturamento bruto, comissões e lucro líquido do período")]
    #[Response(['data' => ['period' => 'YYYY-MM', 'gross_revenue' => 0.0, 'total_commissions' => 0.0, 'net_profit' => 0.0]], status: 200)]
    public function summary(Request $request): JsonResponse
    {
        $period = $request->query('period', now()->format('Y-m'));

        $summary = $this->commissionService->getSummary(
            clinicId: $request->user()->clinic_id,
            period: $period,
        );

        return response()->json(['data' => $summary]);
    }

    #[Endpoint("Fechar período", "Marca comissões do período como pagas (operação irreversível)")]
    #[Response(['data' => ['total_commissions' => 0, 'total_amount' => 0.0, 'professionals_count' => 0]], status: 200)]
    public function close(Request $request): JsonResponse
    {
        $request->validate([
            'period' => ['required', 'string', 'regex:/^\d{4}-\d{2}$/'],
        ]);

        try {
            $result = $this->commissionService->closePeriod(
                clinicId: $request->user()->clinic_id,
                period: $request->input('period'),
            );
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (\UnderflowException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $result]);
    }
}
