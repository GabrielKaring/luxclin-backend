<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Client;

use App\Http\Controllers\Controller;
use App\Http\Requests\Client\IndexPortalLinkRequestsRequest;
use App\Http\Resources\PortalLinkRequestResource;
use App\Models\User;
use App\Services\Client\PortalLinkRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\ResponseField;
use Knuckles\Scribe\Attributes\UrlParam;

#[Group('Clientes', 'Cadastro e gestão de clientes/pacientes da clínica')]
class PortalLinkRequestController extends Controller
{
    private const EXAMPLE_ID = '019a8c2e-4b1f-7c3d-9e5a-6f7b8c9d0e1f';

    private const EXAMPLE = [
        'id' => self::EXAMPLE_ID,
        'status' => 'pending',
        'name' => 'Maria Souza',
        'email' => 'maria.souza@email.com',
        'phone' => '(11) 98765-4321',
        'client' => [
            'id' => '01a0d8d9-f71d-700c-a452-b58c820d3a2c',
            'name' => 'Maria de Souza',
            'cpf' => '***.456.789-**',
        ],
        'created_at' => '2026-11-16T12:00:00.000000Z',
        'decided_at' => null,
        'decided_by_name' => null,
    ];

    private const FORBIDDEN = ['error' => true, 'code' => 'FORBIDDEN', 'message' => 'Acesso negado.'];

    private const FORBIDDEN_DESCRIPTION = 'Sem patients.edit.';

    private const NOT_FOUND = ['error' => true, 'code' => 'NOT_FOUND', 'message' => 'Recurso não encontrado.'];

    private const NOT_FOUND_DESCRIPTION = 'Pedido que não existe ou que é de outra clínica.';

    private const ALREADY_DECIDED = ['error' => true, 'code' => 'RESOURCE_CONFLICT', 'message' => 'Este pedido já foi decidido.'];

    public function __construct(
        private readonly PortalLinkRequestService $requests,
    ) {}

    #[Endpoint('Listar pedidos de vínculo do portal', 'Cadastros do portal cujo CPF bateu com uma ficha da clínica que ainda não tem acesso. A ficha só ganha e-mail e senha quando alguém aprova o pedido; até lá, a paciente não entra. Mais de um pedido pendente para a mesma ficha é possível, e a equipe escolhe qual aprovar. Lista paginada, do mais antigo para o mais recente, só com os pedidos da própria clínica. name, email e phone são os informados no cadastro do portal; client traz a ficha, com o CPF completo para quem tem patients.view-identity e parcial para os demais. Pedido pendente não expira. Datas em ISO 8601 UTC')]
    #[Response([
        'data' => [self::EXAMPLE],
        'links' => [
            'first' => 'http://localhost/api/v1/portal-link-requests?page=1',
            'last' => 'http://localhost/api/v1/portal-link-requests?page=1',
            'prev' => null,
            'next' => null,
        ],
        'meta' => [
            'current_page' => 1,
            'from' => 1,
            'last_page' => 1,
            'links' => [
                ['url' => null, 'label' => '&laquo; Previous', 'page' => null, 'active' => false],
                ['url' => 'http://localhost/api/v1/portal-link-requests?page=1', 'label' => '1', 'page' => 1, 'active' => true],
                ['url' => null, 'label' => 'Next &raquo;', 'page' => null, 'active' => false],
            ],
            'path' => 'http://localhost/api/v1/portal-link-requests',
            'per_page' => 15,
            'to' => 1,
            'total' => 1,
        ],
    ], status: 200)]
    #[ResponseField('data.decided_at', 'string', 'Quando o pedido foi aprovado ou recusado; null enquanto pendente', nullable: true)]
    #[ResponseField('data.decided_by_name', 'string', 'Quem aprovou ou recusou; null enquanto pendente', nullable: true)]
    #[ResponseField('data.phone', 'string', 'Telefone informado no cadastro do portal; null quando não veio', nullable: true)]
    #[Response(self::FORBIDDEN, status: 403, description: self::FORBIDDEN_DESCRIPTION)]
    public function index(IndexPortalLinkRequestsRequest $request): AnonymousResourceCollection
    {
        return PortalLinkRequestResource::collection($this->requests->list($request->status(), $request->perPage()));
    }

    #[Endpoint('Aprovar pedido de vínculo do portal', 'Libera o portal na ficha: grava nela o e-mail, a senha escolhida no cadastro e o telefone do pedido (quando veio), marca o e-mail como verificado e dá o papel client. Os outros pedidos pendentes da mesma ficha ficam recusados. A paciente recebe o e-mail de acesso liberado e entra com a senha que definiu no cadastro')]
    #[UrlParam('id', 'string', 'Id do pedido de vínculo', example: self::EXAMPLE_ID)]
    #[Response(['data' => ['status' => 'approved', 'decided_at' => '2026-11-16T12:30:00.000000Z', 'decided_by_name' => 'Ana Administradora'] + self::EXAMPLE], status: 200)]
    #[Response(self::FORBIDDEN, status: 403, description: self::FORBIDDEN_DESCRIPTION)]
    #[Response(self::NOT_FOUND, status: 404, description: self::NOT_FOUND_DESCRIPTION)]
    #[Response(self::ALREADY_DECIDED, status: 409, description: 'O pedido já foi aprovado ou recusado. A ficha que deixou de aceitar vínculo (ganhou e-mail ou senha, foi desativada ou removida) responde "A ficha já tem acesso ao portal.", e o e-mail do pedido que ganhou conta depois do cadastro responde "O e-mail deste pedido já está em uso."; nos três casos, nada muda.')]
    public function approve(Request $request, string $id): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        return response()->json(['data' => new PortalLinkRequestResource($this->requests->approve($actor, $this->requests->find($id)))]);
    }

    #[Endpoint('Recusar pedido de vínculo do portal', 'Marca o pedido como recusado. A ficha não muda e a paciente não recebe e-mail; os outros pedidos pendentes da mesma ficha continuam pendentes')]
    #[UrlParam('id', 'string', 'Id do pedido de vínculo', example: self::EXAMPLE_ID)]
    #[Response(['data' => ['status' => 'rejected', 'decided_at' => '2026-11-16T12:30:00.000000Z', 'decided_by_name' => 'Ana Administradora'] + self::EXAMPLE], status: 200)]
    #[Response(self::FORBIDDEN, status: 403, description: self::FORBIDDEN_DESCRIPTION)]
    #[Response(self::NOT_FOUND, status: 404, description: self::NOT_FOUND_DESCRIPTION)]
    #[Response(self::ALREADY_DECIDED, status: 409, description: 'O pedido já foi aprovado ou recusado; nada muda.')]
    public function reject(Request $request, string $id): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        return response()->json(['data' => new PortalLinkRequestResource($this->requests->reject($actor, $this->requests->find($id)))]);
    }
}
