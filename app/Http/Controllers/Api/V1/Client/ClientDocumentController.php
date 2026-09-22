<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Client;

use App\Http\Controllers\Controller;
use App\Http\Requests\Client\StoreClientDocumentRequest;
use App\Http\Resources\ClientDocumentResource;
use App\Models\User;
use App\Services\Client\ClientDocumentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Documentos do paciente', 'Termos, exames e receitas anexados à ficha do paciente')]
class ClientDocumentController extends Controller
{
    public function __construct(
        private readonly ClientDocumentService $documents,
    ) {}

    #[Endpoint('Listar documentos', 'Documentos do paciente, do mais recente para o mais antigo, com URL assinada de curta duração')]
    #[Response(['data' => []], status: 200)]
    public function index(Request $request, User $client): AnonymousResourceCollection
    {
        return ClientDocumentResource::collection($this->documents->list($request->user(), $client));
    }

    #[Endpoint('Anexar documento', 'Envia um PDF, JPEG ou PNG de até 10 MB para a ficha do paciente')]
    #[Response(['data' => []], status: 201)]
    public function store(StoreClientDocumentRequest $request, User $client): JsonResponse
    {
        $document = $this->documents->upload($request->user(), $client, $request->validated());

        return response()->json(['data' => new ClientDocumentResource($document)], 201);
    }

    #[Endpoint('Remover documento', 'Apaga o documento da ficha e o arquivo do armazenamento')]
    #[Response([], status: 204)]
    public function destroy(Request $request, User $client, string $id): JsonResponse
    {
        $this->documents->remove($request->user(), $client, $id);

        return response()->json(null, 204);
    }
}
