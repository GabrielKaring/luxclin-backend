<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\Ml\EvaluationUnitData;
use App\DTOs\Ml\EvaluationUnitsData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EvaluationUnitsResource extends JsonResource
{
    public static $wrap = null;

    public function __construct(
        EvaluationUnitsData $resource,
        private readonly string $tenantId,
    ) {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        return [
            'tenant_id' => $this->tenantId,
            'feature_date' => $this->resource->featureDate->toDateString(),
            'feature_version' => $this->resource->featureVersion,
            'horizon_days' => $this->resource->horizonDays,
            'suppressed' => $this->resource->suppressed,
            'units' => array_map(
                fn (EvaluationUnitData $unit): array => [
                    'unit_id' => $unit->unitId,
                    'history_days' => $unit->historyDays,
                    'values' => (object) $unit->values,
                    'outcome_procedure_ids' => $unit->outcomeProcedureIds,
                ],
                $this->resource->units,
            ),
        ];
    }
}
