<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\Ml\ProcedurePropensityData;
use App\DTOs\Ml\ProcedurePropensityItemData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProcedurePropensityResource extends JsonResource
{
    public static $wrap = null;

    public function __construct(
        ProcedurePropensityData $resource,
        private readonly string $tenantId,
    ) {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        return [
            'tenant_id' => $this->tenantId,
            'age_band' => $this->resource->ageBand?->label(),
            'feature_date' => $this->resource->featureDate->toDateString(),
            'feature_version' => $this->resource->featureVersion,
            'sample_size' => $this->resource->sampleSize,
            'procedures' => array_map(
                fn (ProcedurePropensityItemData $item): array => [
                    'procedure_id' => $item->procedureId,
                    'procedure_name' => $item->procedureName,
                    'share' => $item->share,
                    'min_age' => $item->minAge,
                    'max_age' => $item->maxAge,
                ],
                $this->resource->procedures,
            ),
        ];
    }
}
