<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\Ml\ProcedureSequenceData;
use App\DTOs\Ml\ProcedureSequenceItemData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProcedureSequenceResource extends JsonResource
{
    public static $wrap = null;

    public function __construct(
        ProcedureSequenceData $resource,
        private readonly string $tenantId,
    ) {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        return [
            'tenant_id' => $this->tenantId,
            'age_band' => $this->resource->ageBand?->label(),
            'procedure_id' => $this->resource->procedureId,
            'procedure_name' => $this->resource->procedureName,
            'feature_date' => $this->resource->featureDate->toDateString(),
            'feature_version' => $this->resource->featureVersion,
            'horizon_days' => $this->resource->horizonDays,
            'cohort_size' => $this->resource->cohortSize,
            'band_size' => $this->resource->bandSize,
            'next_procedures' => array_map(
                fn (ProcedureSequenceItemData $item): array => [
                    'procedure_id' => $item->procedureId,
                    'procedure_name' => $item->procedureName,
                    'patients_count' => $item->patientsCount,
                    'band_count' => $item->bandCount,
                    'days_p25' => $item->daysP25,
                    'days_median' => $item->daysMedian,
                    'days_p75' => $item->daysP75,
                    'min_age' => $item->minAge,
                    'max_age' => $item->maxAge,
                ],
                $this->resource->nextProcedures,
            ),
        ];
    }
}
