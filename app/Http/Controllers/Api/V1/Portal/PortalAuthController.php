<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Portal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Portal\PortalRegisterConfirmRequest;
use App\Http\Requests\Portal\PortalRegisterRequest;
use App\Http\Resources\UserResource;
use App\Services\Auth\PortalRegistrationService;
use Illuminate\Http\JsonResponse;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\Unauthenticated;

#[Group('Portal do Cliente', 'Endpoints do portal self-service do paciente')]
class PortalAuthController extends Controller
{
    public function __construct(
        private readonly PortalRegistrationService $registration,
    ) {}

    #[Endpoint('Registro do cliente', 'Registra a intenção de cadastro e envia o link de confirmação, onde o cliente define a senha. A conta só é criada quando o link é confirmado. Endereço que já tem conta recebe a mesma resposta e, no lugar do link, um e-mail orientando a entrar ou recuperar a senha. Repetir o cadastro com o mesmo endereço na mesma clínica reenvia o e-mail: a intenção pendente é substituída, com prazo renovado, e só o link mais recente vale.')]
    #[Unauthenticated]
    #[Response(['data' => ['message' => 'Enviamos um e-mail para você confirmar o cadastro.']], status: 202)]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => 'Os dados fornecidos são inválidos.', 'details' => ['clinic_id' => ['Esta clínica ainda não está atendendo pelo portal.']]], status: 422, description: 'Dados inválidos, domínio de e-mail sem servidor de e-mail, clínica inexistente, com o cadastro pendente ou com o teste gratuito vencido. Nenhum caso depende de o e-mail ou o CPF já terem conta.')]
    #[Response(['error' => true, 'code' => 'TOO_MANY_REQUESTS', 'message' => 'Muitas tentativas. Aguarde alguns instantes e tente de novo.'], status: 429, description: 'Teto de 30 por minuto e 60 por hora por IP, e de 3 por hora por endereço, o mesmo para endereço com e sem conta. O reenvio do e-mail é este mesmo POST e entra na conta. O cabeçalho Retry-After diz quantos segundos esperar.')]
    public function register(PortalRegisterRequest $request): JsonResponse
    {
        $this->registration->register(
            $request->validated('clinic_id'),
            $request->validated('name'),
            $request->validated('email'),
            $request->validated('cpf'),
            $request->validated('phone'),
        );

        return response()->json([
            'data' => ['message' => 'Enviamos um e-mail para você confirmar o cadastro.'],
        ], 202);
    }

    #[Endpoint('Confirmar registro do cliente', 'Troca o token do link de confirmação pela conta do cliente, com a senha definida aqui, e abre a sessão. Ficha da recepção na mesma clínica, com o CPF informado no cadastro e ainda sem e-mail e sem senha, é vinculada; sem ficha, a conta é criada. O link vale uma vez só.')]
    #[Unauthenticated]
    #[Response(['data' => ['user' => ['id' => '01900000-0000-7000-8000-000000000002', 'name' => 'Maria Souza', 'email' => 'maria.souza@email.com'], 'token_type' => 'Bearer', 'expires_in' => 3600, 'access_token' => 'string', 'refresh_token' => 'string', 'refresh_token_expires_in' => 604800]], status: 201)]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => 'Os dados fornecidos são inválidos.', 'details' => ['token' => ['Não foi possível concluir o cadastro com este link. Faça o cadastro de novo ou procure a clínica.']]], status: 422, description: 'Recusa única para token inexistente, vencido ou já usado, CPF cuja ficha já tem acesso ao portal, e-mail que ganhou conta depois do cadastro e clínica que deixou de aceitar cadastro. Senha fora da política responde em details.password.')]
    #[Response(['error' => true, 'code' => 'TOO_MANY_REQUESTS', 'message' => 'Muitas tentativas. Aguarde alguns instantes e tente de novo.'], status: 429, description: 'Mesmo teto de troca de credencial do /auth/set-password, por token e por IP. O cabeçalho Retry-After diz quantos segundos esperar.')]
    public function confirm(PortalRegisterConfirmRequest $request): JsonResponse
    {
        $result = $this->registration->confirm(
            $request->validated('token'),
            $request->validated('password'),
        );

        return response()->json([
            'data' => array_merge(['user' => new UserResource($result['user'])], $result['tokens']),
        ], 201);
    }
}
