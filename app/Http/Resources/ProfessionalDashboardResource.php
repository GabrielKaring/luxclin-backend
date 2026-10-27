<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\Dashboard\ProfessionalDashboardData;
use App\Models\Appointment;
use App\Models\Procedure;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProfessionalDashboardResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var ProfessionalDashboardData $data */
        $data = $this->resource;

        return [
            'today' => [
                'date' => $data->date,
                'total' => $data->todayTotal,
                'by_status' => $data->countsByStatus,
                'commission_amount' => $data->commissionAmount,
            ],
            'upcoming' => $data->upcoming
                ->map(fn (Appointment $appointment): array => [
                    'id' => $appointment->id,
                    'starts_at' => $appointment->starts_at?->toISOString(),
                    'ends_at' => $appointment->ends_at?->toISOString(),
                    'status' => $appointment->status->value,
                    'client' => $this->identified($appointment->client),
                    'procedure' => $this->identified($appointment->procedure),
                ])
                ->values()
                ->all(),
            'month' => [
                'period' => $data->period,
                'procedures_completed' => $data->proceduresCompleted,
                'commission_amount' => $data->monthCommissionAmount,
            ],
        ];
    }

    /**
     * Cliente ou procedimento removido depois do agendamento devolve nulo, e a
     * chave continua presente: o cartão perde o nome, não a linha da agenda.
     * O procedimento chega resolvido mesmo excluído, porque a relação do
     * agendamento traz o histórico, então aqui o descarte é explícito.
     *
     * @return ?array{id: string, name: string}
     */
    private function identified(User|Procedure|null $model): ?array
    {
        if ($model === null || $model->trashed()) {
            return null;
        }

        return [
            'id' => $model->id,
            'name' => $model->name,
        ];
    }
}
