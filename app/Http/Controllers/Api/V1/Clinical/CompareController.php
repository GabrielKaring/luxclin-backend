<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Clinical;

use App\Http\Controllers\Controller;
use App\Http\Requests\Clinical\CompareSessionsRequest;
use App\Http\Resources\ComparisonSessionResource;
use App\Models\User;
use App\Services\Clinical\ClinicalRecordService;
use Illuminate\Http\JsonResponse;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Prontuário', 'Registro da evolução clínica do paciente')]
class CompareController extends Controller
{
    public function __construct(
        private readonly ClinicalRecordService $service,
    ) {}

    #[Endpoint('Comparação entre sessões', 'Retorna duas sessões do paciente lado a lado, com as fotos before e after em resolução completa')]
    #[Response([
        'data' => [
            'session_a' => [
                'id' => '9b1f8c2e-4d3a-4c5b-8e7f-1a2b3c4d5e6f',
                'date' => '2026-05-02T14:00:00.000000Z',
                'procedure_name' => 'Limpeza de pele',
                'professional_name' => 'Dra. Helena Prado',
                'before_photos' => [],
                'after_photos' => [],
            ],
            'session_b' => [
                'id' => '7c2e9d4f-5b6a-4d7c-9f8e-2b3c4d5e6f7a',
                'date' => '2026-06-13T09:30:00.000000Z',
                'procedure_name' => 'Limpeza de pele',
                'professional_name' => 'Dra. Helena Prado',
                'before_photos' => [],
                'after_photos' => [],
            ],
        ],
    ], status: 200)]
    public function __invoke(CompareSessionsRequest $request, User $client): JsonResponse
    {
        $validated = $request->validated();

        $comparison = $this->service->compareSessions(
            $request->user(),
            $client,
            $validated['session_a'],
            $validated['session_b'],
        );

        return response()->json([
            'data' => [
                'session_a' => new ComparisonSessionResource($comparison['session_a']),
                'session_b' => new ComparisonSessionResource($comparison['session_b']),
            ],
        ]);
    }
}
