<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\Analytics\ProcedureRulesData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property ProcedureRulesData $resource
 */
class ProcedureRulesResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'procedure_id' => $this->resource->procedureId,
            'procedure_name' => $this->resource->procedureName,
            'age_band' => $this->resource->ageBand?->label(),
            'feature_date' => $this->resource->featureDate->toDateString(),
            'feature_version' => $this->resource->featureVersion,
            'model_version' => $this->resource->modelVersion,
            'horizon_days' => $this->resource->horizonDays,
            'cohort_size' => $this->resource->cohortSize,
            'low_confidence' => $this->resource->lowConfidence,
            'rules' => NextProcedureRuleResource::collection($this->resource->rules),
        ];
    }
}
