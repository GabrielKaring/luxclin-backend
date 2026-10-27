<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProfessionalDashboardResource;
use App\Services\Dashboard\ProfessionalDashboardService;
use Illuminate\Http\Request;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\ResponseField;

#[Group('Painel', 'Indicadores consolidados da operação da clínica')]
class ProfessionalDashboardController extends Controller
{
    public function __construct(
        private readonly ProfessionalDashboardService $dashboard,
    ) {}

    #[Endpoint('Painel do profissional', 'Indicadores do próprio profissional autenticado, com dia e mês no fuso da clínica. Não recebe parâmetro: os números são sempre de quem chama, nunca de um colega. O total do dia soma todos os status, inclusive cancelados e faltas, e by_status traz todos os casos, zerados quando não houve ocorrência. upcoming lista os próximos cinco atendimentos ainda em aberto a partir de agora, sem se limitar ao dia de hoje, e cliente ou procedimento removido depois do agendamento vem nulo. Os únicos valores em dinheiro são today.commission_amount e month.commission_amount, a comissão de quem chama no dia e no mês; o resto do faturamento sai dos endpoints do módulo financeiro')]
    #[ResponseField('data.today.commission_amount', 'string', 'Soma das comissões, abertas e pagas, de quem chama cujo atendimento começa hoje no fuso da clínica, com duas casas decimais ("0.00" sem comissão no dia). Nulo quando a clínica não usa comissão (uses_commission), quando o plano não tem o módulo financeiro ou quando quem chama não tem financial.view-own-commissions', nullable: true)]
    #[ResponseField('data.month.commission_amount', 'string', 'Soma das comissões, abertas e pagas, de quem chama no período month.period, o mesmo recorte do extrato de comissões, com duas casas decimais ("0.00" sem comissão no mês). Nulo quando a clínica não usa comissão (uses_commission), quando o plano não tem o módulo financeiro ou quando quem chama não tem financial.view-own-commissions', nullable: true)]
    #[Response(['data' => [
        'today' => [
            'date' => '2026-08-31',
            'total' => 6,
            'by_status' => [
                'pending' => 1,
                'confirmed' => 3,
                'in_progress' => 1,
                'completed' => 1,
                'cancelled' => 0,
                'no_show' => 0,
            ],
            'commission_amount' => '150.00',
        ],
        'upcoming' => [
            [
                'id' => '01900000-0000-7000-8000-000000000010',
                'starts_at' => '2026-08-31T17:00:00.000000Z',
                'ends_at' => '2026-08-31T18:00:00.000000Z',
                'status' => 'confirmed',
                'client' => ['id' => '01900000-0000-7000-8000-000000000020', 'name' => 'Maria Silva'],
                'procedure' => ['id' => '01900000-0000-7000-8000-000000000030', 'name' => 'Limpeza de pele'],
            ],
        ],
        'month' => ['period' => '2026-08', 'procedures_completed' => 42, 'commission_amount' => '3250.00'],
    ]], status: 200)]
    public function __invoke(Request $request): ProfessionalDashboardResource
    {
        return new ProfessionalDashboardResource(
            $this->dashboard->overview($request->user())
        );
    }
}
