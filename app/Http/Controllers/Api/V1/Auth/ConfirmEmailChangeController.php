<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ConfirmEmailChangeRequest;
use App\Services\Auth\EmailChangeService;
use Illuminate\Http\JsonResponse;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\Unauthenticated;

#[Group('Autenticação', 'Endpoints de autenticação via OAuth2 Proxy')]
#[Unauthenticated]
class ConfirmEmailChangeController extends Controller
{
    public function __construct(
        private readonly EmailChangeService $emailChange,
    ) {}

    #[Endpoint('Confirmar a troca do e-mail', 'Troca o e-mail da conta pelo endereço pendente a partir do token do link enviado a ele, e encerra todas as sessões da conta')]
    #[Response(['data' => ['email' => 'novo@clinica.com.br']], status: 200)]
    #[Response(['error' => true, 'code' => 'EMAIL_CHANGE_LINK_EXPIRED', 'message' => 'Este link expirou ou não é mais válido. Peça um novo em Configurações → Segurança.'], status: 422, description: 'Token vencido, desconhecido ou substituído por um pedido mais novo.')]
    #[Response(['error' => true, 'code' => 'EMAIL_CHANGE_LINK_USED', 'message' => 'Este link já foi usado.'], status: 422, description: 'Token já consumido.')]
    #[Response(['error' => true, 'code' => 'EMAIL_ADDRESS_TAKEN', 'message' => 'Este endereço passou a ser usado por outra conta. Seu e-mail atual continua valendo.'], status: 422, description: 'O endereço passou a ser de outra conta depois do pedido. A troca pendente é descartada.')]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => 'Os dados fornecidos são inválidos.', 'details' => ['token' => ['O link de confirmação é obrigatório.']]], status: 422)]
    public function __invoke(ConfirmEmailChangeRequest $request): JsonResponse
    {
        $user = $this->emailChange->confirm($request->validated('token'));

        return response()->json(['data' => ['email' => $user->email]]);
    }
}
