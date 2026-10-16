<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\Analytics\NextProcedureRuleData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property NextProcedureRuleData $resource
 */
class NextProcedureRuleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'procedure_id' => $this->resource->procedureId,
            'procedure_name' => $this->resource->procedureName,
            'support_count' => $this->resource->supportCount,
            'confidence' => $this->resource->confidence,
            'lift' => $this->resource->lift,
            'days_p25' => $this->resource->daysP25,
            'days_median' => $this->resource->daysMedian,
            'days_p75' => $this->resource->daysP75,
            'evidence' => new RecommendationEvidenceResource($this->resource->evidence),
        ];
    }
}
