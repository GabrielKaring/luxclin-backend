<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\BroadcastingAuthRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Broadcast;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\ResponseField;

#[Group('Autenticação', 'Endpoints de autenticação via OAuth2 Proxy')]
class BroadcastingAuthController extends Controller
{
    #[Endpoint('Autorizar canal de tempo real', 'Assina a entrada no canal privado do WebSocket no formato do protocolo Pusher. Só autoriza o canal do próprio usuário (private-users.{id}). Responde também com a clínica bloqueada, o teste gratuito vencido ou o primeiro acesso incompleto.')]
    #[Response(['auth' => 'app-key:5f2b0c1e9d8a7b6c5d4e3f2a1b0c9d8e7f6a5b4c3d2e1f0a9b8c7d6e5f4a3b2c'], status: 200)]
    #[ResponseField('auth', 'string', 'Assinatura da conexão no canal, entregue ao servidor de WebSocket')]
    #[Response(['error' => true, 'code' => 'UNAUTHENTICATED', 'message' => 'Não autenticado.'], status: 401, description: 'Sem token de acesso válido.')]
    #[Response(['error' => true, 'code' => 'FORBIDDEN', 'message' => 'Acesso negado.'], status: 403, description: 'Canal de outro usuário ou que não existe.')]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => 'Os dados fornecidos são inválidos.', 'details' => ['channel_name' => ['O canal informado é inválido.']]], status: 422, description: 'socket_id fora do formato, ou canal que não é privado simples: sem o prefixo private-, ou private-encrypted-.')]
    public function __invoke(BroadcastingAuthRequest $request): JsonResponse
    {
        return response()->json(Broadcast::auth($request));
    }
}
