<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\Analytics\AgeBandRecommendationData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AgeBandRecommendationResource extends JsonResource
{
    public function __construct(AgeBandRecommendationData $resource)
    {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        return [
            'age_band' => $this->resource->ageBand->label(),
            'feature_date' => $this->resource->featureDate->toDateString(),
            'feature_version' => $this->resource->featureVersion,
            'model_version' => $this->resource->modelVersion,
            'low_confidence' => $this->resource->lowConfidence,
            'recommendations' => ProcedureRecommendationResource::collection($this->resource->recommendations),
        ];
    }
}
