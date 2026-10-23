<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Privacy;

use App\Enums\DataSubjectRequestChannel;
use App\Enums\DataSubjectRequestType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Privacy\StoreClinicDataSubjectRequestRequest;
use App\Http\Requests\Privacy\StoreDataSubjectRequestRequest;
use App\Http\Resources\ClientResource;
use App\Http\Resources\ClinicalRecordResource;
use App\Http\Resources\ClinicDataSubjectRequestResource;
use App\Http\Resources\DataSubjectRequestResource;
use App\Http\Resources\ExportedClientDocumentResource;
use App\Http\Resources\ExportedClientNoteResource;
use App\Models\DataSubjectRequest;
use App\Models\User;
use App\Services\Privacy\DataSubjectRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Privacidade (LGPD)', 'Solicitações do titular sobre os próprios prontuários')]
class DataSubjectRequestController extends Controller
{
    public function __construct(
        private readonly DataSubjectRequestService $service,
    ) {}

    #[Endpoint('Listar as próprias solicitações', 'O cliente lista as solicitações de privacidade que registrou')]
    #[Response(['data' => []], status: 200)]
    public function index(Request $request): JsonResponse
    {
        $solicitations = $this->service->listForSubject($request->user()->id);

        return response()->json(['data' => DataSubjectRequestResource::collection($solicitations)]);
    }

    #[Endpoint('Listar solicitações de um titular', 'Lista as solicitações de privacidade de um titular específico; exige privacy.manage')]
    #[Response(['data' => []], status: 200)]
    public function indexForClient(Request $request, User $client): JsonResponse
    {
        $solicitations = $this->service->listForClientAsStaff($request->user(), $client);

        return response()->json(['data' => ClinicDataSubjectRequestResource::collection($solicitations)]);
    }

    #[Endpoint('Registrar solicitação', 'O cliente solicita exportação (portabilidade) ou exclusão dos seus prontuários')]
    #[Response(['data' => []], status: 201)]
    #[Response(['error' => true, 'code' => 'RESOURCE_CONFLICT', 'message' => 'Já existe uma solicitação pendente deste tipo para este paciente.', 'suggestions' => []], status: 409)]
    public function store(StoreDataSubjectRequestRequest $request): JsonResponse
    {
        $solicitation = $this->service->createForClient(
            $request->user(),
            $request->enum('type', DataSubjectRequestType::class),
        );

        return response()->json(['data' => new DataSubjectRequestResource($solicitation)], 201);
    }

    #[Endpoint('Registrar solicitação em nome do titular', 'Quem tem privacy.manage registra a solicitação de um paciente da clínica, com o canal pelo qual o pedido chegou. Paciente já anonimizado é recusado com 409, qualquer que seja o tipo')]
    #[Response(['data' => []], status: 201)]
    #[Response(['error' => true, 'code' => 'RESOURCE_CONFLICT', 'message' => 'Este paciente já foi anonimizado.', 'suggestions' => []], status: 409, description: 'o paciente já foi anonimizado, qualquer que seja o tipo')]
    #[Response(['error' => true, 'code' => 'RESOURCE_CONFLICT', 'message' => 'Já existe uma solicitação pendente deste tipo para este paciente.', 'suggestions' => []], status: 409, description: 'já há solicitação pendente do mesmo tipo')]
    public function storeForClient(StoreClinicDataSubjectRequestRequest $request, User $client): JsonResponse
    {
        $solicitation = $this->service->registerForClientAsStaff(
            $request->user(),
            $client,
            $request->enum('type', DataSubjectRequestType::class),
            $request->enum('channel', DataSubjectRequestChannel::class),
            $request->validated('notes'),
        );

        return response()->json(['data' => new ClinicDataSubjectRequestResource($solicitation)], 201);
    }

    #[Endpoint('Executar exportação', 'Executa uma solicitação de exportação, com privacy.manage, e devolve os prontuários, as anotações e os metadados dos documentos do titular')]
    #[Response(['data' => ['client' => [], 'records' => [], 'notes' => [], 'documents' => []]], status: 200)]
    public function export(Request $request, DataSubjectRequest $dataSubjectRequest): JsonResponse
    {
        $export = $this->service->executeExport($request->user(), $dataSubjectRequest);

        return response()->json([
            'data' => [
                'client' => new ClientResource($export['client']),
                'records' => ClinicalRecordResource::collection($export['records']),
                'notes' => ExportedClientNoteResource::collection($export['notes']),
                'documents' => ExportedClientDocumentResource::collection($export['documents']),
            ],
        ]);
    }

    #[Endpoint('Executar anonimização', 'Executa a exclusão, com privacy.manage, anonimizando o titular e removendo as fotos e encerrando as sessões dele, preservando os registros clínicos')]
    #[Response(['data' => []], status: 200)]
    public function anonymize(Request $request, DataSubjectRequest $dataSubjectRequest): JsonResponse
    {
        $executed = $this->service->executeAnonymization($request->user(), $dataSubjectRequest);

        return response()->json(['data' => new ClinicDataSubjectRequestResource($executed)]);
    }
}
