<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\Analytics\ClientRecommendationData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ClientRecommendationResource extends JsonResource
{
    public function __construct(ClientRecommendationData $resource)
    {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        return [
            'client_id' => $this->resource->clientId,
            'feature_date' => $this->resource->featureDate->toDateString(),
            'feature_version' => $this->resource->featureVersion,
            'model_version' => $this->resource->modelVersion,
            'age_band' => $this->resource->ageBand?->label(),
            'missing_age' => $this->resource->missingAge,
            'below_minimum_age' => $this->resource->belowMinimumAge,
            'low_confidence' => $this->resource->lowConfidence,
            'recommendations' => ProcedureRecommendationResource::collection($this->resource->recommendations),
        ];
    }
}
