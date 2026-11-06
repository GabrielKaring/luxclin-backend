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

#[Group('Configurações da Clínica', 'Grade semanal de funcionamento, fuso e uso de comissão da própria clínica (leitura com settings.view-clinic, escrita com settings.manage-clinic)')]
class ClinicSettingsController extends Controller
{
    public function __construct(
        private readonly ClinicSettingsService $service,
    ) {}

    #[Endpoint('Consultar configuração', 'Retorna o fuso, a grade semanal e se a clínica remunera por comissão')]
    #[Response(['data' => ['id' => 'uuid', 'timezone' => 'America/Sao_Paulo', 'uses_commission' => true, 'business_hours' => UpdateClinicSettingsRequest::BUSINESS_HOURS_EXAMPLE]], status: 200)]
    public function show(Request $request): JsonResponse
    {
        return response()->json([
            'data' => new ClinicSettingsResource($this->service->show($request->user())),
        ]);
    }

    #[Endpoint('Atualizar configuração', 'Atualiza a grade semanal, que é obrigatória, e opcionalmente o fuso e o uso de comissão da clínica. A janela única de topo (`opening_time`/`closing_time`) é recusada com 422. Com o uso de comissão desligado, atendimento concluído deixa de gerar comissão. Agendamento futuro em aberto que cabia no funcionamento anterior e não cabe no novo — dia fechado ou janela encurtada — é marcado para revisão, e `flagged_for_review` diz quantos foram, por dia.')]
    #[Response(['data' => ['id' => 'uuid', 'timezone' => 'America/Sao_Paulo', 'uses_commission' => true, 'business_hours' => UpdateClinicSettingsRequest::BUSINESS_HOURS_EXAMPLE, 'flagged_for_review' => [['weekday' => 0, 'count' => 3]]]], status: 200)]
    public function update(UpdateClinicSettingsRequest $request): JsonResponse
    {
        $result = $this->service->update($request->user(), $request->validated());

        return response()->json([
            'data' => (new ClinicSettingsResource($result->clinic))
                ->withFlaggedForReview($result->flaggedForReview),
        ]);
    }
}
