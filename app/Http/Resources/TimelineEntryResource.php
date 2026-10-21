<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\ClinicalRecord;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

/**
 * Entrada da linha do tempo do paciente.
 *
 * @mixin ClinicalRecord
 */
class TimelineEntryResource extends JsonResource
{
    public function __construct(ClinicalRecord $record, private readonly bool $canAddPhotos = false)
    {
        parent::__construct($record);
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'appointment_id' => $this->appointment_id,
            'date' => ($this->appointment?->starts_at ?? $this->created_at)?->toISOString(),
            'procedure_name' => $this->appointment?->procedure?->name,
            'professional_name' => $this->professional?->name,
            'notes_summary' => $this->notes === null ? null : Str::limit($this->notes, 200),
            'notes' => $this->notes,
            'skin_observations' => $this->skin_observations ?? [],
            'applied_products' => $this->applied_products ?? [],
            'status' => $this->status->value,
            'can_add_photos' => $this->canAddPhotos,
            'photos' => ClinicalRecordPhotoResource::collection($this->whenLoaded('photos')),
            'addenda' => AddendumResource::collection($this->whenLoaded('addenda')),
        ];
    }
}
