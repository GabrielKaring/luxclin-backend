<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Resource;

use App\DTOs\Resource\ProcedureData;
use App\Http\Controllers\Controller;
use App\Http\Requests\Resource\IndexProcedureRequest;
use App\Http\Requests\Resource\StoreProcedureRequest;
use App\Http\Requests\Resource\UpdateProcedureRequest;
use App\Http\Resources\ProcedureResource;
use App\Models\Procedure;
use App\Services\Resource\ProcedureService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\ResponseField;

#[Group('Procedimentos', 'Gestão de procedimentos da clínica')]
class ProcedureController extends Controller
{
    private const EXAMPLE = [
        'id' => '01a0d916-80c0-7320-befd-7c1fa807b511',
        'name' => 'Limpeza de pele',
        'description' => 'Limpeza profunda com extração.',
        'category' => 'facial',
        'category_label' => 'Facial',
        'duration_minutes' => 60,
        'price' => '180.00',
        'commission_type' => 'percentage',
        'commission_value' => '10.00',
        'room_required' => true,
        'available_online' => true,
        'is_active' => true,
        'min_age' => null,
        'max_age' => null,
        'equipment' => [],
        'professionals' => [],
        'created_at' => '2026-09-25T15:01:59.000000Z',
        'updated_at' => '2026-09-25T15:01:59.000000Z',
    ];

    public function __construct(
        private readonly ProcedureService $procedureService,
    ) {}

    #[Endpoint('Listar procedimentos', 'Retorna procedimentos da clínica com paginação, busca e filtro por ativo')]
    #[Response(['data' => [self::EXAMPLE]], status: 200)]
    #[ResponseField('data.category', 'string', 'Categoria do procedimento: facial, body, technology, injectable, evaluation ou other; null sem categoria', nullable: true)]
    #[ResponseField('data.category_label', 'string', 'Rótulo da categoria (Facial, Corporal, Tecnologia, Injetáveis, Avaliação ou Outros); null sem categoria', nullable: true)]
    public function index(IndexProcedureRequest $request): AnonymousResourceCollection
    {
        $procedures = $this->procedureService->list(
            admin: $request->user(),
            search: $request->query('search'),
            active: $request->activeFilter(),
        );

        return ProcedureResource::collection($procedures);
    }

    #[Endpoint('Criar procedimento', 'Cria novo procedimento na clínica')]
    #[Response(['data' => self::EXAMPLE], status: 201)]
    #[ResponseField('data.category', 'string', 'Categoria do procedimento: facial, body, technology, injectable, evaluation ou other; null sem categoria', nullable: true)]
    #[ResponseField('data.category_label', 'string', 'Rótulo da categoria (Facial, Corporal, Tecnologia, Injetáveis, Avaliação ou Outros); null sem categoria', nullable: true)]
    public function store(StoreProcedureRequest $request): JsonResponse
    {
        $procedure = $this->procedureService->create(
            admin: $request->user(),
            data: ProcedureData::fromRequest($request),
        );

        return response()->json(['data' => new ProcedureResource($procedure)], 201);
    }

    #[Endpoint('Atualizar procedimento', 'Atualiza dados do procedimento')]
    #[Response(['data' => self::EXAMPLE], status: 200)]
    #[ResponseField('data.category', 'string', 'Categoria do procedimento: facial, body, technology, injectable, evaluation ou other; null sem categoria', nullable: true)]
    #[ResponseField('data.category_label', 'string', 'Rótulo da categoria (Facial, Corporal, Tecnologia, Injetáveis, Avaliação ou Outros); null sem categoria', nullable: true)]
    public function update(UpdateProcedureRequest $request, Procedure $procedure): JsonResponse
    {
        $updated = $this->procedureService->update(
            procedure: $procedure,
            data: ProcedureData::fromRequest($request),
        );

        return response()->json(['data' => new ProcedureResource($updated)]);
    }

    #[Endpoint('Excluir procedimento', 'Exclusão lógica: o procedimento sai dos cadastros e o histórico que aponta para ele é preservado')]
    #[Response([], status: 204)]
    public function destroy(Procedure $procedure): JsonResponse
    {
        $this->procedureService->delete($procedure);

        return response()->json(null, 204);
    }

    #[Endpoint('Inativar procedimento', 'Inativa o procedimento (marca is_active=false)')]
    #[Response(['data' => [...self::EXAMPLE, 'is_active' => false]], status: 200)]
    public function deactivate(Procedure $procedure): JsonResponse
    {
        $deactivated = $this->procedureService->deactivate($procedure);

        return response()->json(['data' => new ProcedureResource($deactivated)]);
    }

    #[Endpoint('Reativar procedimento', 'Reativa o procedimento (marca is_active=true)')]
    #[Response(['data' => self::EXAMPLE], status: 200)]
    public function activate(Procedure $procedure): JsonResponse
    {
        $activated = $this->procedureService->activate($procedure);

        return response()->json(['data' => new ProcedureResource($activated)]);
    }
}
