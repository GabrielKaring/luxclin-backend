<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProfessionalLookupResource;
use App\Services\User\UserService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Profissionais', 'Listagem dos profissionais da clínica para filtros de agenda e financeiro')]
class ProfessionalController extends Controller
{
    public function __construct(
        private readonly UserService $userService,
    ) {}

    #[Endpoint('Listar profissionais', 'Lista quem atende na clínica autenticada (papel professional ou owner), incluindo inativos, ordenados por nome')]
    #[Response(['data' => [['id' => 'uuid', 'name' => 'Ana Lima']]], status: 200)]
    public function __invoke(Request $request): AnonymousResourceCollection
    {
        return ProfessionalLookupResource::collection(
            $this->userService->listProfessionals($request->user())
        );
    }
}
