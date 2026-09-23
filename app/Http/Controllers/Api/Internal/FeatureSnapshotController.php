<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Internal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Ml\ShowFeatureSnapshotRequest;
use App\Http\Resources\FeatureSnapshotResource;
use App\Services\Ml\FeatureStoreQueryService;

class FeatureSnapshotController extends Controller
{
    public function __construct(
        private readonly FeatureStoreQueryService $featureStore,
    ) {}

    public function show(ShowFeatureSnapshotRequest $request, string $client): FeatureSnapshotResource
    {
        return new FeatureSnapshotResource($this->featureStore->vigentSnapshot(
            $request->tenantId(),
            $client,
            $request->featureDate(),
        ));
    }
}
