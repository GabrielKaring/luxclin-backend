<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Internal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Ml\ShowFeatureSnapshotRequest;
use App\Http\Requests\Ml\ShowProcedurePropensityRequest;
use App\Http\Resources\FeatureSnapshotResource;
use App\Http\Resources\ProcedurePropensityResource;
use App\Services\Ml\FeatureStoreQueryService;
use App\Services\Ml\ProcedurePropensityService;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class FeatureStoreController extends Controller
{
    public function __construct(
        private readonly FeatureStoreQueryService $featureStore,
        private readonly ProcedurePropensityService $propensity,
    ) {}

    public function show(ShowFeatureSnapshotRequest $request, string $client): FeatureSnapshotResource
    {
        $snapshot = $this->featureStore->vigentSnapshot(
            $request->tenantId(),
            $client,
            $request->featureDate(),
        );

        if ($snapshot === null) {
            throw new NotFoundHttpException;
        }

        return new FeatureSnapshotResource($snapshot);
    }

    public function propensity(ShowProcedurePropensityRequest $request): ProcedurePropensityResource
    {
        $aggregate = $this->propensity->aggregate(
            $request->tenantId(),
            $request->ageBand(),
            $request->featureDate(),
        );

        if ($aggregate === null) {
            throw new NotFoundHttpException;
        }

        return new ProcedurePropensityResource($aggregate, $request->tenantId());
    }
}
