<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Client;

use App\Http\Controllers\Controller;
use App\Http\Requests\Client\StoreClientNoteRequest;
use App\Http\Resources\ClientNoteResource;
use App\Models\ClientNote;
use App\Models\User;
use App\Services\Client\ClientNoteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Anotações clínicas', 'Anotações livres da equipe sobre o paciente, com autoria')]
class ClientNoteController extends Controller
{
    public function __construct(
        private readonly ClientNoteService $notes,
    ) {}

    #[Endpoint('Listar anotações', 'Anotações do paciente, da mais recente para a mais antiga. Sem medical-records.full-access, só do paciente que o próprio usuário atendeu, mesmo com patients.view, e o de outro paciente dá 404; a mesma regra vale para registrar, corrigir e remover')]
    #[Response(['data' => []], status: 200)]
    public function index(Request $request, User $client): JsonResponse
    {
        $actor = $request->user();

        return response()->json([
            'data' => $this->notes->list($actor, $client)
                ->map(fn (ClientNote $note): ClientNoteResource => $this->present($actor, $note))
                ->values(),
        ]);
    }

    #[Endpoint('Registrar anotação', 'Adiciona uma anotação ao paciente, assinada pelo usuário autenticado. Paciente que o próprio usuário não atendeu, sem medical-records.full-access, dá 404')]
    #[Response(['data' => []], status: 201)]
    public function store(StoreClientNoteRequest $request, User $client): JsonResponse
    {
        $actor = $request->user();
        $note = $this->notes->add($actor, $client, $request->validated());

        return response()->json(['data' => $this->present($actor, $note)], 201);
    }

    #[Endpoint('Corrigir anotação', 'Muda o texto de uma anotação; só o autor ou quem tem medical-records.full-access. Paciente que o próprio usuário não atendeu, sem medical-records.full-access, dá 404')]
    #[Response(['data' => []], status: 200)]
    #[Response(['error' => true, 'code' => 'FORBIDDEN', 'message' => 'Acesso negado.'], status: 403)]
    public function update(StoreClientNoteRequest $request, User $client, string $id): JsonResponse
    {
        $actor = $request->user();
        $note = $this->notes->change($actor, $client, $id, $request->validated());

        return response()->json(['data' => $this->present($actor, $note)]);
    }

    #[Endpoint('Remover anotação', 'Tira a anotação da ficha do paciente; só o autor ou quem tem medical-records.full-access. Paciente que o próprio usuário não atendeu, sem medical-records.full-access, dá 404')]
    #[Response([], status: 204)]
    #[Response(['error' => true, 'code' => 'FORBIDDEN', 'message' => 'Acesso negado.'], status: 403)]
    public function destroy(Request $request, User $client, string $id): JsonResponse
    {
        $this->notes->remove($request->user(), $client, $id);

        return response()->json(null, 204);
    }

    private function present(User $actor, ClientNote $note): ClientNoteResource
    {
        return new ClientNoteResource($note, $this->notes->canEdit($actor, $note));
    }
}
