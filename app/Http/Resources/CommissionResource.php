<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Linha do extrato de comissões. Não expõe `clinic_id` — o isolamento entre
 * clínicas é do HasTenantScope, e o id do tenant não é dado de negócio para
 * quem consome a tela. Também não traz nada do cliente do atendimento.
 */
class CommissionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'period' => $this->period,
            'status' => $this->status->value,
            'paid_at' => $this->paid_at?->toISOString(),
            'price' => $this->price,
            'commission_type' => $this->commission_type->value,
            'commission_value' => $this->commission_value,
            'amount' => $this->amount,
            'procedure_id' => $this->procedure_id,
            'procedure_name' => $this->whenLoaded('procedure', fn () => $this->procedure->name),
            'appointment_id' => $this->appointment_id,
            'appointment_date' => $this->whenLoaded('appointment', fn () => $this->appointment->starts_at?->toISOString()),
            'professional_id' => $this->professional_id,
            'professional_name' => $this->whenLoaded('professional', fn () => $this->professional->name),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
