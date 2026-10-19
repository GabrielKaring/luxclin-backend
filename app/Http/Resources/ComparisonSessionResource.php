<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Um dos lados da comparação entre sessões, com as fotos já separadas por
 * momento pelo Service.
 */
class ComparisonSessionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $record = $this->resource['record'];

        return [
            'id' => $record->id,
            'date' => ($record->appointment?->starts_at ?? $record->created_at)?->toISOString(),
            'procedure_name' => $record->appointment?->procedure?->name,
            'professional_name' => $record->professional?->name,
            'before_photos' => ClinicalRecordPhotoResource::collection($this->resource['before']),
            'after_photos' => ClinicalRecordPhotoResource::collection($this->resource['after']),
        ];
    }
}
