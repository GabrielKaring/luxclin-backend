<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProcedureResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'category' => $this->category?->value,
            'category_label' => $this->category?->label(),
            'duration_minutes' => $this->duration_minutes,
            'price' => $this->price,
            'commission_type' => $this->commission_type,
            'commission_value' => $this->commission_value,
            'room_required' => $this->room_required,
            'available_online' => $this->available_online,
            'is_active' => $this->is_active,
            'min_age' => $this->min_age,
            'max_age' => $this->max_age,
            'equipment' => EquipmentResource::collection($this->whenLoaded('equipment')),
            'professionals' => ProfessionalLookupResource::collection($this->whenLoaded('professionals')),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
