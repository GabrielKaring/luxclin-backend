<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\Analytics\ProcedureRecommendationData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property ProcedureRecommendationData $resource
 */
class ProcedureRecommendationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'procedure_id' => $this->resource->procedureId,
            'procedure_name' => $this->resource->procedureName,
            'propensity_score' => $this->resource->propensityScore,
            'evidence' => new RecommendationEvidenceResource($this->resource->evidence),
        ];
    }
}
