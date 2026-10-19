<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\ClinicalRecord;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ClinicalRecord
 */
class ClinicalRecordResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'appointment_id' => $this->appointment_id,
            'client_id' => $this->client_id,
            'professional_id' => $this->professional_id,
            'notes' => $this->notes,
            'skin_observations' => $this->skin_observations ?? [],
            'applied_products' => $this->applied_products ?? [],
            'status' => $this->status->value,
            'finalized_at' => $this->finalized_at?->toISOString(),
            'photos' => ClinicalRecordPhotoResource::collection($this->whenLoaded('photos')),
            'addenda' => AddendumResource::collection($this->whenLoaded('addenda')),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
