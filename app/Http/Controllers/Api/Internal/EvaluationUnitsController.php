<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Internal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Ml\ShowEvaluationUnitsRequest;
use App\Http\Resources\EvaluationUnitsResource;
use App\Services\Ml\EvaluationUnitsService;

class EvaluationUnitsController extends Controller
{
    public function __construct(
        private readonly EvaluationUnitsService $evaluationUnits,
    ) {}

    public function show(ShowEvaluationUnitsRequest $request): EvaluationUnitsResource
    {
        $units = $this->evaluationUnits->forDate($request->tenantId(), $request->featureDate());

        return new EvaluationUnitsResource($units, $request->tenantId());
    }
}
