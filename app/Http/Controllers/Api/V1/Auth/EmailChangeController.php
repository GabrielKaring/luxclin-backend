<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\EmailChangeRequest;
use App\Services\Auth\EmailChangeService;
use Illuminate\Http\JsonResponse;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Autenticação', 'Endpoints de autenticação via OAuth2 Proxy')]
class EmailChangeController extends Controller
{
    public function __construct(
        private readonly EmailChangeService $emailChange,
    ) {}

    #[Endpoint('Pedir a troca do e-mail', 'Guarda o endereço novo como pendente, envia a ele o link de confirmação e avisa o endereço atual. O e-mail da conta só muda depois da confirmação; a resposta é a mesma quando o endereço já pertence a outra conta')]
    #[Response(['data' => ['pending_email' => 'novo@clinica.com.br']], status: 202)]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => 'Os dados fornecidos são inválidos.', 'details' => ['current_password' => ['A senha informada está incorreta.']]], status: 422)]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => 'Os dados fornecidos são inválidos.', 'details' => ['email' => ['O novo e-mail é igual ao atual.']]], status: 422)]
    public function store(EmailChangeRequest $request): JsonResponse
    {
        $user = $this->emailChange->request(
            user: $request->user(),
            email: $request->validated('email'),
        );

        return response()->json(['data' => ['pending_email' => $user->pending_email]], 202);
    }
}
