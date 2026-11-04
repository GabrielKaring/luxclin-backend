<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\Analytics\NextProcedureSuggestionData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property NextProcedureSuggestionData $resource
 */
class NextProcedureSuggestionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'procedure_id' => $this->resource->procedureId,
            'procedure_name' => $this->resource->procedureName,
            'confidence' => $this->resource->confidence,
            'lift' => $this->resource->lift,
            'expected_from' => $this->resource->expectedFrom->toDateString(),
            'expected_on' => $this->resource->expectedOn->toDateString(),
            'expected_to' => $this->resource->expectedTo->toDateString(),
            'window_status' => $this->resource->windowStatus->value,
            'age_band' => $this->resource->ageBand?->label(),
            'evidence' => new RecommendationEvidenceResource($this->resource->evidence),
        ];
    }
}
