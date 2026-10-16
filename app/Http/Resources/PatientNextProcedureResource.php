<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\Analytics\PatientNextProcedureData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property PatientNextProcedureData $resource
 */
class PatientNextProcedureResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $last = $this->resource->lastProcedure;

        return [
            'client_id' => $this->resource->clientId,
            'feature_date' => $this->resource->featureDate->toDateString(),
            'feature_version' => $this->resource->featureVersion,
            'model_version' => $this->resource->modelVersion,
            'age_band' => $this->resource->ageBand?->label(),
            'missing_age' => $this->resource->missingAge,
            'below_minimum_age' => $this->resource->belowMinimumAge,
            'low_confidence' => $this->resource->lowConfidence,
            'last_procedure' => $last === null ? null : [
                'procedure_id' => $last->procedureId,
                'procedure_name' => $last->procedureName,
                'days_since' => $last->daysSince,
            ],
            'suggestions' => NextProcedureSuggestionResource::collection($this->resource->suggestions),
        ];
    }
}
