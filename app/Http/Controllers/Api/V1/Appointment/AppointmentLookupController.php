<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Appointment;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProfessionalLookupResource;
use App\Http\Resources\RoomResource;
use App\Services\Appointment\AppointmentLookupService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Agendamentos', 'Agendamento com validação simultânea de recursos (permissões appointments.*)')]
class AppointmentLookupController extends Controller
{
    public function __construct(
        private readonly AppointmentLookupService $lookup,
    ) {}

    #[Endpoint('Profissionais por procedimento', 'Lista quem atende o procedimento: ativos, vinculados a ele e com perfil profissional na clínica, qualquer que seja o papel')]
    #[Response(['data' => [['id' => 'uuid', 'name' => 'Ana Lima']]], status: 200)]
    public function professionals(Request $request, string $procedure): AnonymousResourceCollection
    {
        return ProfessionalLookupResource::collection(
            $this->lookup->professionalsForProcedure($request->user(), $procedure)
        );
    }

    #[Endpoint('Salas compatíveis por procedimento', 'Lista as salas ativas compatíveis com o procedimento: as que atendem a todos os equipamentos exigidos. Equipamento portátil não restringe a sala; quando nenhuma sala atende a todos, a lista vem vazia')]
    #[Response(['data' => [['id' => 'uuid', 'name' => 'Sala 1']]], status: 200)]
    public function rooms(Request $request, string $procedure): AnonymousResourceCollection
    {
        return RoomResource::collection(
            $this->lookup->roomsForProcedure($request->user(), $procedure)
        );
    }
}
