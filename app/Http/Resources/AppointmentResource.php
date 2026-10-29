<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AppointmentResource extends JsonResource
{
    private ?bool $generatesCommission = null;

    public function withCommissionForecast(bool $generatesCommission): static
    {
        $this->generatesCommission = $generatesCommission;

        return $this;
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status->value,
            'starts_at' => $this->starts_at?->toISOString(),
            'ends_at' => $this->ends_at?->toISOString(),
            'price' => $request->user()?->seesAppointmentPrice() ? $this->price : null,
            'notes' => $this->notes,
            'review_reason' => $this->review_reason,
            'cancelled_at' => $this->cancelled_at?->toISOString(),
            'cancellation_reason' => $this->cancellation_reason,
            'late_cancellation' => (bool) $this->late_cancellation,
            'client_id' => $this->client_id,
            'professional_id' => $this->professional_id,
            'procedure_id' => $this->procedure_id,
            'room_id' => $this->room_id,
            'equipment_ids' => $this->equipment->pluck('id')->values(),
            'client' => $this->whenLoaded('client', fn () => [
                'id' => $this->client->id,
                'name' => $this->client->name,
            ]),
            'professional' => $this->whenLoaded('professional', fn () => [
                'id' => $this->professional->id,
                'name' => $this->professional->name,
            ]),
            'procedure' => $this->whenLoaded('procedure', fn () => [
                'id' => $this->procedure->id,
                'name' => $this->procedure->name,
                'duration_minutes' => $this->procedure->duration_minutes,
            ]),
            'room' => $this->whenLoaded('room', fn () => [
                'id' => $this->room->id,
                'name' => $this->room->name,
            ]),
            'reminder' => $this->reminder === null ? null : [
                'status' => $this->reminder->status->value,
                'reason' => $this->reminder->reason?->value,
                'sent_at' => $this->reminder->sent_at?->toISOString(),
            ],
            'generates_commission' => $this->when($this->generatesCommission !== null, $this->generatesCommission),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
