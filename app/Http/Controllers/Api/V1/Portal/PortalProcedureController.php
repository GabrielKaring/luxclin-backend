<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Portal;

use App\Http\Controllers\Controller;
use App\Http\Resources\PortalProcedureResource;
use App\Services\Resource\ProcedureService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Portal do Cliente', 'Endpoints do portal self-service do paciente')]
class PortalProcedureController extends Controller
{
    public function __construct(
        private readonly ProcedureService $procedures,
    ) {}

    #[Endpoint('Procedimentos agendáveis', 'Lista os procedimentos que o cliente pode agendar pelo portal: ativos, liberados para agendamento online e com ao menos um profissional vinculado que esteja ativo e tenha perfil profissional na clínica. Clínica sem nenhum devolve lista vazia.')]
    #[Response(['data' => [['id' => 'uuid', 'name' => 'Limpeza de Pele', 'description' => null, 'duration_minutes' => 60, 'price' => '180.00']]], status: 200)]
    public function index(Request $request): AnonymousResourceCollection
    {
        return PortalProcedureResource::collection(
            $this->procedures->listBookableOnline($request->user())
        );
    }
}
