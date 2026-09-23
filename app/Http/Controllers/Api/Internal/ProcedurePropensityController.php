<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Internal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Ml\ShowProcedurePropensityRequest;
use App\Http\Resources\ProcedurePropensityResource;
use App\Services\Ml\ProcedurePropensityService;

class ProcedurePropensityController extends Controller
{
    public function __construct(
        private readonly ProcedurePropensityService $propensity,
    ) {}

    public function show(ShowProcedurePropensityRequest $request): ProcedurePropensityResource
    {
        $aggregate = $this->propensity->aggregate(
            $request->tenantId(),
            $request->ageBand(),
            $request->featureDate(),
        );

        return new ProcedurePropensityResource($aggregate, $request->tenantId());
    }
}
