<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProfessionalResource;
use App\Services\User\UserService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\ResponseField;

#[Group('Profissionais', 'Listagem dos profissionais da clínica para filtros de agenda e financeiro')]
class ProfessionalController extends Controller
{
    public function __construct(
        private readonly UserService $userService,
    ) {}

    #[Endpoint('Listar profissionais', 'Lista quem atende na clínica autenticada (papel professional ou owner), incluindo inativos, ordenados por nome')]
    #[Response(['data' => [[
        'id' => 'uuid',
        'name' => 'Ana Lima',
        'email' => 'ana@example.com',
        'is_owner' => false,
        'is_active' => true,
        'pending_activation' => false,
        'job_title' => 'Biomédica esteta',
        'council_registration' => 'CRBM 12345',
        'specialties' => [['value' => 'facial', 'label' => 'Facial'], ['value' => 'injectable', 'label' => 'Injetáveis']],
        'procedure_ids' => ['uuid'],
        'upcoming_appointments_count' => 3,
    ]]], status: 200)]
    #[ResponseField('data.email', 'string', 'E-mail de acesso')]
    #[ResponseField('data.is_owner', 'boolean', 'Tem o papel owner na clínica')]
    #[ResponseField('data.is_active', 'boolean', 'Conta ativa; a listagem inclui inativos')]
    #[ResponseField('data.pending_activation', 'boolean', 'Convite ainda não aceito (e-mail não verificado)')]
    #[ResponseField('data.job_title', 'string', 'Função; null sem perfil profissional', nullable: true)]
    #[ResponseField('data.council_registration', 'string', 'Registro no conselho de classe; null sem perfil ou sem registro', nullable: true)]
    #[ResponseField('data.specialties', 'object[]', 'Categorias distintas dos procedimentos ativos vinculados, na ordem das categorias; procedimento sem categoria não entra')]
    #[ResponseField('data.procedure_ids', 'string[]', 'Procedimentos ativos vinculados ao profissional')]
    #[ResponseField('data.upcoming_appointments_count', 'integer', 'Agendamentos pendentes ou confirmados que ainda vão começar')]
    public function __invoke(Request $request): AnonymousResourceCollection
    {
        return ProfessionalResource::collection(
            $this->userService->listProfessionals($request->user())
        );
    }
}
