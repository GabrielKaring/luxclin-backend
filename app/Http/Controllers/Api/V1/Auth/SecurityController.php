<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Repositories\Contracts\TokenRepositoryInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Segurança', 'Sessões abertas da própria conta')]
class SecurityController extends Controller
{
    public function __construct(
        private readonly TokenRepositoryInterface $tokens,
    ) {}

    #[Endpoint('Listar sessões', 'Sessões vivas da conta autenticada, da mais recente para a mais antiga. A sessão que faz a chamada vem marcada como atual')]
    #[Response(['data' => []], status: 200)]
    public function index(Request $request): JsonResponse
    {
        $currentId = $request->user()->token()->id;

        $sessions = array_map(fn (array $session): array => [
            'id' => $session['id'],
            'name' => $session['name'],
            'current' => $session['id'] === (string) $currentId,
            'created_at' => $session['created_at']?->toISOString(),
            'expires_at' => $session['expires_at']?->toISOString(),
        ], $this->tokens->listSessions($request->user()->id));

        return response()->json(['data' => $sessions]);
    }

    #[Endpoint('Encerrar uma sessão', 'Revoga a sessão informada; encerrar a própria derruba o acesso em uso')]
    #[Response([], status: 204)]
    public function destroy(Request $request, string $id): JsonResponse
    {
        $owned = array_column($this->tokens->listSessions($request->user()->id), 'id');

        abort_unless(in_array($id, $owned, true), 404);

        $this->tokens->revokeSession($id);

        return response()->json(null, 204);
    }

    #[Endpoint('Encerrar todas as sessões', 'Revoga todas as sessões da conta, inclusive a atual')]
    #[Response([], status: 204)]
    public function destroyAll(Request $request): JsonResponse
    {
        $this->tokens->revokeAllSessions($request->user()->id);

        return response()->json(null, 204);
    }
}
