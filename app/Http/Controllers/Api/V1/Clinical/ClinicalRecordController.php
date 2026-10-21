<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Clinical;

use App\Http\Controllers\Controller;
use App\Http\Requests\Clinical\StoreAddendumRequest;
use App\Http\Requests\Clinical\StoreClinicalRecordRequest;
use App\Http\Requests\Clinical\UpdateClinicalRecordRequest;
use App\Http\Resources\AddendumResource;
use App\Http\Resources\ClinicalRecordResource;
use App\Models\Appointment;
use App\Models\ClinicalRecord;
use App\Services\Clinical\ClinicalRecordService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Prontuário', 'Registro da evolução clínica do paciente')]
class ClinicalRecordController extends Controller
{
    public function __construct(
        private readonly ClinicalRecordService $service,
    ) {}

    #[Endpoint('Criar prontuário', 'Registra a evolução clínica de um atendimento (in_progress ou completed)')]
    #[Response(['data' => []], status: 201)]
    #[Response(['error' => true, 'code' => 'RESOURCE_CONFLICT'], status: 409)]
    public function store(StoreClinicalRecordRequest $request, Appointment $appointment): JsonResponse
    {
        $record = $this->service->createForAppointment($request->user(), $appointment, $request->validated());

        return response()->json(['data' => new ClinicalRecordResource($record)], 201);
    }

    #[Endpoint('Atualizar prontuário', 'Atualiza a evolução clínica de um prontuário em rascunho (finalizado é imutável)')]
    #[Response(['data' => []], status: 200)]
    public function update(UpdateClinicalRecordRequest $request, ClinicalRecord $record): JsonResponse
    {
        $updated = $this->service->update($request->user(), $record->id, $request->validated());

        return response()->json(['data' => new ClinicalRecordResource($updated)]);
    }

    #[Endpoint('Finalizar prontuário', 'Torna o prontuário imutável e conclui o atendimento; exige a evolução da sessão')]
    #[Response(['data' => []], status: 200)]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => 'Os dados fornecidos são inválidos.', 'details' => ['notes' => ['Registre a evolução da sessão antes de finalizar.']]], status: 422, description: 'prontuário sem evolução')]
    public function finalize(Request $request, ClinicalRecord $record): JsonResponse
    {
        $finalized = $this->service->finalize($request->user(), $record->id);

        return response()->json(['data' => new ClinicalRecordResource($finalized)]);
    }

    #[Endpoint('Adicionar adendo', 'Complementa um prontuário finalizado sem alterar o registro original')]
    #[Response(['data' => []], status: 201)]
    public function storeAddendum(StoreAddendumRequest $request, ClinicalRecord $record): JsonResponse
    {
        $addendum = $this->service->addAddendum($request->user(), $record->id, $request->validated()['notes']);

        return response()->json(['data' => new AddendumResource($addendum)], 201);
    }
}
