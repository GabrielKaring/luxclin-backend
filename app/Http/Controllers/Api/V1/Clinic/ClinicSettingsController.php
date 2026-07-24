<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Clinic;

use App\Http\Controllers\Controller;
use App\Http\Requests\Clinic\UpdateClinicSettingsRequest;
use App\Http\Resources\ClinicSettingsResource;
use App\Services\Clinic\ClinicSettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;

#[Group('Configurações da Clínica', 'Janela de funcionamento e fuso da própria clínica (admin/owner)')]
class ClinicSettingsController extends Controller
{
    public function __construct(
        private readonly ClinicSettingsService $service,
    ) {}

    #[Endpoint('Consultar configuração', 'Retorna o fuso e a janela de funcionamento da clínica')]
    #[Response(['data' => ['id' => 'uuid', 'timezone' => 'America/Sao_Paulo', 'opening_time' => '08:00', 'closing_time' => '18:00']], status: 200)]
    public function show(Request $request): JsonResponse
    {
        return response()->json([
            'data' => new ClinicSettingsResource($this->service->show($request->user())),
        ]);
    }

    #[Endpoint('Atualizar configuração', 'Atualiza a janela de funcionamento (e opcionalmente o fuso) da clínica')]
    #[Response(['data' => ['id' => 'uuid', 'timezone' => 'America/Sao_Paulo', 'opening_time' => '09:00', 'closing_time' => '19:00']], status: 200)]
    public function update(UpdateClinicSettingsRequest $request): JsonResponse
    {
        $clinic = $this->service->update($request->user(), $request->validated());

        return response()->json([
            'data' => new ClinicSettingsResource($clinic),
        ]);
    }
}
