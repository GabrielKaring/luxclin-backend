<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Client;

use App\Http\Controllers\Controller;
use App\Http\Requests\Client\StoreClientDocumentRequest;
use App\Http\Resources\ClientDocumentResource;
use App\Models\ClientDocument;
use App\Models\User;
use App\Services\Client\ClientDocumentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Documentos do paciente', 'Termos, exames e receitas anexados à ficha do paciente')]
class ClientDocumentController extends Controller
{
    public function __construct(
        private readonly ClientDocumentService $documents,
    ) {}

    #[Endpoint('Listar documentos', 'Documentos do paciente, do mais recente para o mais antigo, com URL assinada de curta duração. Sem medical-records.full-access, só do paciente que o próprio usuário atendeu, mesmo com patients.view, e o de outro paciente dá 404; a mesma regra vale para anexar e remover')]
    #[Response(['data' => []], status: 200)]
    public function index(Request $request, User $client): JsonResponse
    {
        $actor = $request->user();

        return response()->json([
            'data' => $this->documents->list($actor, $client)
                ->map(fn (ClientDocument $document): ClientDocumentResource => $this->present($actor, $document))
                ->values(),
        ]);
    }

    #[Endpoint('Anexar documento', 'Envia um PDF, JPEG ou PNG de até 8 MB para a ficha do paciente. Paciente que o próprio usuário não atendeu, sem medical-records.full-access, dá 404')]
    #[Response(['data' => []], status: 201)]
    public function store(StoreClientDocumentRequest $request, User $client): JsonResponse
    {
        $actor = $request->user();
        $document = $this->documents->upload($actor, $client, $request->validated());

        return response()->json(['data' => $this->present($actor, $document)], 201);
    }

    #[Endpoint('Remover documento', 'Apaga o documento da ficha e o arquivo do armazenamento; só quem enviou ou quem tem medical-records.full-access. Paciente que o próprio usuário não atendeu, sem medical-records.full-access, dá 404')]
    #[Response([], status: 204)]
    #[Response(['error' => true, 'code' => 'FORBIDDEN', 'message' => 'Acesso negado.'], status: 403)]
    public function destroy(Request $request, User $client, string $id): JsonResponse
    {
        $this->documents->remove($request->user(), $client, $id);

        return response()->json(null, 204);
    }

    private function present(User $actor, ClientDocument $document): ClientDocumentResource
    {
        return new ClientDocumentResource($document, $this->documents->canDelete($actor, $document));
    }
}
