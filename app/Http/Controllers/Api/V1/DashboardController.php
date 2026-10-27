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
use Knuckles\Scribe\Attributes\ResponseField;

#[Group('Painel', 'Indicadores consolidados da operação da clínica')]
class DashboardController extends Controller
{
    public function __construct(
        private readonly DashboardService $dashboard,
    ) {}

    #[Endpoint('Painel administrativo', 'Indicadores operacionais da clínica autenticada, com dia e mês no fuso da própria clínica. O total do dia soma todos os status, inclusive cancelados e faltas, e by_status traz todos os casos, zerados quando não houve ocorrência. comparison repete a contagem do dia anterior, com o delta absoluto e o percentual — nulo quando ontem não teve atendimento, porque sair de zero não tem variação definida. inactive_resources lista sala, equipamento ou procedimento desativado que ainda tem atendimento marcado. occupancy traz a taxa do dia e a de cada sala ativa, nula em dia fechado; occupancy.comparison traz a taxa de ontem e a diferença em pontos, nula quando um dos dois dias está fechado. month.procedures_completed conta os procedimentos concluídos do mês inteiro; month.comparison traz os concluídos do mês anterior do dia 1º até o mesmo dia de hoje — limitado ao último dia dele —, e o delta_percent compara esse número com o mesmo trecho do mês corrente, do dia 1º até hoje, nulo quando o mês anterior não teve nenhum. month.conflicts_blocked conta os agendamentos que a agenda recusou neste mês, na criação ou na edição pela equipe, por profissional, sala ou equipamento já ocupado; repetir a mesma tentativa (mesma pessoa, recurso e horário pedido) conta uma vez. month.no_show conta as faltas do mês até hoje e soma em amount o preço gravado em cada atendimento com falta, em string com duas casas decimais ("0.00" sem falta); month.no_show.comparison traz o mesmo do mês anterior do dia 1º até o mesmo dia de hoje, e o delta_percent compara as contagens, nulo quando o mês anterior não teve falta. Os dois amount só chegam a quem tem financial.view-reports e com o módulo financial no plano da clínica; sem um dos dois vêm nulos, e as contagens continuam. revenue traz a receita realizada do dia e a de ontem em string com duas casas decimais ("0.00" sem receita), com o delta_percent nulo quando ontem não teve receita; só chega a quem tem financial.view-reports e com o módulo financial no plano, e sem um dos dois vem nula, sem mudar a forma da resposta. O relatório financeiro continua sendo o lugar do faturamento detalhado')]
    #[ResponseField('data.month.no_show.amount', 'string', 'Soma do preço gravado nos atendimentos com falta do mês até hoje, com duas casas decimais ("0.00" sem falta). Nulo sem financial.view-reports ou sem o módulo financial no plano', nullable: true)]
    #[ResponseField('data.month.no_show.comparison.amount', 'string', 'Soma do preço gravado nos atendimentos com falta do mês anterior, do dia 1º até o mesmo dia de hoje, com duas casas decimais. Nulo sem financial.view-reports ou sem o módulo financial no plano', nullable: true)]
    #[ResponseField('data.today.revenue', 'object', 'Receita realizada do dia e a de ontem. Nulo sem financial.view-reports ou sem o módulo financial no plano', nullable: true)]
    #[ResponseField('data.today.revenue.today', 'string', 'Receita realizada do dia (preço dos atendimentos concluídos), com duas casas decimais ("0.00" sem receita)')]
    #[ResponseField('data.today.revenue.previous', 'string', 'Receita realizada de ontem, com duas casas decimais ("0.00" sem receita)')]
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
            'comparison' => [
                'date' => '2026-08-27',
                'total' => 6,
                'by_status' => [
                    'pending' => 2,
                    'confirmed' => 2,
                    'in_progress' => 0,
                    'completed' => 1,
                    'cancelled' => 1,
                    'no_show' => 0,
                ],
                'delta' => 1,
                'delta_percent' => 17,
            ],
            'occupancy' => [
                'rate' => 72,
                'busy_minutes' => 950,
                'available_minutes' => 1320,
                'rooms' => [
                    [
                        'id' => '01900000-0000-7000-8000-000000000003',
                        'name' => 'Sala 1',
                        'rate' => 82,
                        'busy_minutes' => 270,
                    ],
                ],
                'comparison' => ['date' => '2026-08-27', 'rate' => 65, 'delta_points' => 7],
            ],
            'revenue' => ['today' => '4820.00', 'previous' => '4300.00', 'delta_percent' => 12],
        ],
        'month' => [
            'period' => '2026-08',
            'procedures_completed' => 34,
            'comparison' => ['period' => '2026-07', 'procedures_completed' => 25, 'delta_percent' => 36],
            'conflicts_blocked' => 4,
            'no_show' => [
                'count' => 4,
                'amount' => '640.00',
                'comparison' => ['period' => '2026-07', 'count' => 6, 'amount' => '900.00', 'delta_percent' => -33],
            ],
        ],
        'inactive_resources' => [
            ['type' => 'room', 'id' => '01900000-0000-7000-8000-000000000003', 'name' => 'Sala 2'],
        ],
    ]], status: 200)]
    public function __invoke(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->dashboard->overview($request->user()),
        ]);
    }
}
