<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Privacy;

use App\Http\Controllers\Controller;
use App\Http\Requests\Privacy\StoreDataSubjectRequestRequest;
use App\Http\Resources\DataSubjectRequestResource;
use App\Services\Privacy\DataSubjectRequestService;
use Illuminate\Http\JsonResponse;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Privacidade (LGPD)', 'Solicitações do titular sobre os próprios prontuários')]
class DataSubjectRequestController extends Controller
{
    public function __construct(
        private readonly DataSubjectRequestService $service,
    ) {}

    #[Endpoint('Registrar solicitação', 'O cliente solicita exportação (portabilidade) ou exclusão dos seus prontuários')]
    #[Response(['data' => []], status: 201)]
    public function store(StoreDataSubjectRequestRequest $request): JsonResponse
    {
        $solicitation = $this->service->createForClient($request->user(), $request->validated());

        return response()->json(['data' => new DataSubjectRequestResource($solicitation)], 201);
    }
}
