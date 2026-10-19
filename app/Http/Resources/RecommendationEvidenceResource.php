<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\Analytics\RecommendationEvidenceData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property RecommendationEvidenceData $resource
 */
class RecommendationEvidenceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'share_percent' => $this->resource->sharePercent,
            'sample_size' => $this->resource->sampleSize,
            'summary' => $this->resource->summary,
        ];
    }
}
