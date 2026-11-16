<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Settings;

use App\Enums\ClinicRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdatePermissionMatrixRequest;
use App\Http\Resources\PermissionMatrixResource;
use App\Http\Resources\RolePermissionsResource;
use App\Services\Settings\PermissionMatrixService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\UrlParam;

#[Group('Permissões da Equipe', 'Matriz papel × permissão da própria clínica: o que cada papel de equipe pode fazer')]
class PermissionMatrixController extends Controller
{
    public function __construct(
        private readonly PermissionMatrixService $service,
    ) {}

    #[Endpoint('Consultar matriz de permissões', 'Retorna o catálogo agrupado por módulo, na ordem de exibição, e o conjunto de permissões de cada papel de equipe da clínica: sempre owner, admin, professional e receptionist, nessa ordem. O owner traz todas as permissões do catálogo e editable false. O papel client e a permissão do portal ficam fora. Cada módulo diz se faz parte do plano da clínica (available) e, quando não faz, o menor plano que o inclui (required_plan: profissional ou premium). Os papéis trazem o que está gravado, inclusive permissão de módulo fora do plano, que não vale enquanto o plano não incluir o módulo')]
    #[Response(['data' => [
        'modules' => [[
            'key' => 'appointments',
            'label' => 'Agenda',
            'available' => true,
            'required_plan' => null,
            'permissions' => [
                ['key' => 'appointments.view-all', 'label' => 'Ver a agenda da clínica'],
                ['key' => 'appointments.edit', 'label' => 'Editar agendamentos'],
            ],
        ], [
            'key' => 'analytics',
            'label' => 'Análises',
            'available' => false,
            'required_plan' => 'premium',
            'permissions' => [
                ['key' => 'analytics.view', 'label' => 'Ver análises e recomendações'],
            ],
        ]],
        'roles' => [
            ['name' => 'owner', 'editable' => false, 'permissions' => ['appointments.view-all', 'appointments.edit']],
            ['name' => 'admin', 'editable' => true, 'permissions' => ['appointments.view-all', 'appointments.edit']],
            ['name' => 'professional', 'editable' => true, 'permissions' => []],
            ['name' => 'receptionist', 'editable' => true, 'permissions' => ['appointments.view-all']],
        ],
    ]], status: 200)]
    #[Response(['error' => true, 'code' => 'FORBIDDEN', 'message' => 'Acesso negado.'], status: 403)]
    public function show(Request $request): JsonResponse
    {
        return response()->json([
            'data' => new PermissionMatrixResource($this->service->show($request->user())),
        ]);
    }

    #[Endpoint('Atualizar permissões do papel', 'Substitui o conjunto inteiro de permissões do papel na clínica do usuário autenticado; lista vazia deixa o papel sem permissão. Vale a partir da próxima requisição de quem tem o papel. Cada permissão concedida ou revogada fica registrada na trilha de auditoria. O owner não é editável, e papel fora dos quatro de equipe, inclusive o client, não existe nesta rota. Módulo fora do plano da clínica fica congelado: conceder permissão dele responde 422, e a que o papel já tinha continua gravada mesmo ausente da lista. Quem edita só concede e revoga permissão que ele mesmo tem: conceder uma que não tem responde 422 na posição do item, e revogar uma que não tem responde 422 em permissions; manter no papel a que ele não tem é permitido. Com 422 nada é gravado')]
    #[UrlParam('role', 'string', 'Papel de equipe: owner, admin, professional ou receptionist. O owner não é editável e responde 403', example: 'receptionist')]
    #[Response(['data' => ['name' => 'receptionist', 'editable' => true, 'permissions' => ['appointments.view-all', 'appointments.edit']]], status: 200)]
    #[Response(['error' => true, 'code' => 'FORBIDDEN', 'message' => 'Acesso negado.'], status: 403, description: 'sem settings.manage-team, ou o papel é owner')]
    #[Response(['error' => true, 'code' => 'NOT_FOUND', 'message' => 'Recurso não encontrado.'], status: 404, description: 'papel fora de owner, admin, professional e receptionist')]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => 'Os dados fornecidos são inválidos.', 'details' => ['permissions.0' => ['A permissão informada não faz parte da matriz de permissões da equipe.']]], status: 422)]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => 'Os dados fornecidos são inválidos.', 'details' => ['permissions.1' => ['A permissão informada é de um módulo que não faz parte do plano da clínica.']]], status: 422, description: 'permissão nova de módulo fora do plano da clínica')]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => 'Os dados fornecidos são inválidos.', 'details' => ['permissions.2' => ['Só é possível conceder uma permissão que você também tem.']]], status: 422, description: 'concessão de permissão que quem edita não tem')]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => 'Os dados fornecidos são inválidos.', 'details' => ['permissions' => ['Só é possível revogar uma permissão que você também tem.']]], status: 422, description: 'revogação de permissão que quem edita não tem')]
    public function update(UpdatePermissionMatrixRequest $request, ClinicRole $role): JsonResponse
    {
        return response()->json([
            'data' => new RolePermissionsResource(
                $this->service->update($request->user(), $role, $request->permissions()),
            ),
        ]);
    }
}
