<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Dashboard\DashboardActivityRequest;
use App\Http\Resources\AppointmentActivityResource;
use App\Services\Dashboard\DashboardActivityService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Painel', 'Indicadores consolidados da operação da clínica')]
class DashboardActivityController extends Controller
{
    public function __construct(
        private readonly DashboardActivityService $activity,
    ) {}

    #[Endpoint('Atividade recente', 'Eventos dos agendamentos da clínica autenticada nos últimos 7 dias, do mais recente para o mais antigo. action é created, rescheduled, confirmed, checked_in, completed, cancelled ou no_show; a volta para pendente e a edição que não muda status nem horário não entram. Quando status e horário mudam juntos, vale o status, exceto a volta para pendente do reagendamento, que sai como rescheduled. actor.kind é system quando ninguém autenticado causou o evento (name nulo), client quando foi o próprio cliente e staff nos demais casos. Cliente e procedimento trazem o nome atual; agendamento excluído some do feed')]
    #[Response(['data' => [
        [
            'id' => 1024,
            'occurred_at' => '2026-09-25T13:40:00.000000Z',
            'actor' => ['kind' => 'staff', 'name' => 'Ana Lima'],
            'action' => 'confirmed',
            'appointment' => [
                'id' => '01900000-0000-7000-8000-000000000010',
                'starts_at' => '2026-09-26T17:00:00.000000Z',
                'client_name' => 'Maria Silva',
                'procedure_name' => 'Limpeza de pele',
            ],
        ],
    ]], status: 200)]
    public function __invoke(DashboardActivityRequest $request): AnonymousResourceCollection
    {
        return AppointmentActivityResource::collection(
            $this->activity->recent($request->user(), $request->limit())
        );
    }
}
