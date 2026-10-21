<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ClientAppointmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status->value,
            'starts_at' => $this->starts_at?->toISOString(),
            'ends_at' => $this->ends_at?->toISOString(),
            'price' => $request->user()?->seesAppointmentPrice() ? $this->price : null,
            'procedure' => $this->whenLoaded('procedure', fn () => [
                'id' => $this->procedure->id,
                'name' => $this->procedure->name,
                'duration_minutes' => $this->procedure->duration_minutes,
            ]),
            'professional' => $this->whenLoaded('professional', fn () => [
                'id' => $this->professional->id,
                'name' => $this->professional->name,
            ]),
        ];
    }
}
