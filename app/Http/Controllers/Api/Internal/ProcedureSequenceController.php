<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Internal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Ml\ShowProcedureSequencesRequest;
use App\Http\Resources\ProcedureSequenceResource;
use App\Services\Ml\ProcedureSequenceQueryService;

class ProcedureSequenceController extends Controller
{
    public function __construct(
        private readonly ProcedureSequenceQueryService $sequences,
    ) {}

    public function show(ShowProcedureSequencesRequest $request): ProcedureSequenceResource
    {
        $sequence = $this->sequences->forProcedure(
            $request->tenantId(),
            $request->procedureId(),
            $request->ageBand(),
            $request->featureDate(),
        );

        return new ProcedureSequenceResource($sequence, $request->tenantId());
    }
}
