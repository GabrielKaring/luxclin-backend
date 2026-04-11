<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use Illuminate\Http\Request;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;

#[Group("Autenticação", "Endpoints de autenticação via OAuth2 Proxy")]
class MeController extends Controller
{
    #[Endpoint("Perfil Autenticado", "Retorna os dados do usuário autenticado")]
    public function show(Request $request): UserResource
    {
        return new UserResource($request->user()->load('clinic'));
    }
}
