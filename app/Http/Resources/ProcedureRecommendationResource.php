<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\Analytics\ProcedureRecommendationData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProcedureRecommendationResource extends JsonResource
{
    public function __construct(ProcedureRecommendationData $resource)
    {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        return [
            'procedure_id' => $this->resource->procedureId,
            'procedure_name' => $this->resource->procedureName,
            'propensity_score' => $this->resource->propensityScore,
            'evidence' => [
                'share_percent' => $this->resource->evidence->sharePercent,
                'sample_size' => $this->resource->evidence->sampleSize,
                'summary' => $this->resource->evidence->summary,
            ],
        ];
    }
}
