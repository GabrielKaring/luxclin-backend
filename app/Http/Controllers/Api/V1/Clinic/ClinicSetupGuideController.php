<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Clinic;

use App\Http\Controllers\Controller;
use App\Http\Resources\ClinicSetupGuideResource;
use App\Services\Clinic\ClinicSetupGuideService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\ResponseField;

#[Group('Configurações da Clínica', 'Grade semanal de funcionamento, janela padrão, fuso e uso de comissão da própria clínica (leitura com settings.view-clinic, escrita com settings.manage-clinic)')]
class ClinicSetupGuideController extends Controller
{
    public function __construct(
        private readonly ClinicSetupGuideService $service,
    ) {}

    #[Endpoint('Guia de configuração', 'Estado dos seis passos de configuração da clínica, sempre na ordem clinic, team, rooms, procedures, patients, appointments. Disponível para a equipe (owner, admin, professional, receptionist).')]
    #[Response(['data' => [
        'completed_at' => null,
        'steps' => [
            ['key' => 'clinic', 'completed' => true],
            ['key' => 'team', 'completed' => true],
            ['key' => 'rooms', 'completed' => false],
            ['key' => 'procedures', 'completed' => false],
            ['key' => 'patients', 'completed' => false],
            ['key' => 'appointments', 'completed' => false],
        ],
    ]], status: 200)]
    #[Response(['error' => true, 'code' => 'FORBIDDEN', 'message' => 'Acesso negado.'], status: 403, description: 'papel fora da equipe da clínica')]
    #[ResponseField('data.completed_at', 'string', 'Quando os seis passos ficaram concluídos pela primeira vez, ISO 8601 UTC; null enquanto não ficaram', nullable: true)]
    #[ResponseField('data.steps', 'object[]', 'Os seis passos, cada um com key (clinic, team, rooms, procedures, patients ou appointments) e completed. Um passo concluído pode voltar a ficar pendente')]
    public function show(Request $request): JsonResponse
    {
        return response()->json([
            'data' => new ClinicSetupGuideResource($this->service->forActor($request->user())),
        ]);
    }
}
