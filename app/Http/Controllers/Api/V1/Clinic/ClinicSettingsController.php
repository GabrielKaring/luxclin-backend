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

#[Group('Configurações da Clínica', 'Grade semanal de funcionamento, janela padrão e fuso da própria clínica (admin/owner)')]
class ClinicSettingsController extends Controller
{
    private const BUSINESS_HOURS_EXAMPLE = [
        ['weekday' => 0, 'is_open' => false, 'opening_time' => null, 'closing_time' => null],
        ['weekday' => 1, 'is_open' => true, 'opening_time' => '08:00', 'closing_time' => '18:00'],
        ['weekday' => 2, 'is_open' => true, 'opening_time' => '08:00', 'closing_time' => '18:00'],
        ['weekday' => 3, 'is_open' => true, 'opening_time' => '08:00', 'closing_time' => '18:00'],
        ['weekday' => 4, 'is_open' => true, 'opening_time' => '08:00', 'closing_time' => '18:00'],
        ['weekday' => 5, 'is_open' => true, 'opening_time' => '08:00', 'closing_time' => '18:00'],
        ['weekday' => 6, 'is_open' => true, 'opening_time' => '08:00', 'closing_time' => '12:00'],
    ];

    public function __construct(
        private readonly ClinicSettingsService $service,
    ) {}

    #[Endpoint('Consultar configuração', 'Retorna o fuso, a janela padrão e a grade semanal da clínica')]
    #[Response(['data' => ['id' => 'uuid', 'timezone' => 'America/Sao_Paulo', 'opening_time' => '08:00', 'closing_time' => '18:00', 'business_hours' => self::BUSINESS_HOURS_EXAMPLE]], status: 200)]
    public function show(Request $request): JsonResponse
    {
        return response()->json([
            'data' => new ClinicSettingsResource($this->service->show($request->user())),
        ]);
    }

    #[Endpoint('Atualizar configuração', 'Atualiza a grade semanal, ou a janela padrão, e opcionalmente o fuso da clínica. Fechar um dia marca para revisão os agendamentos futuros em aberto daquele dia da semana, e `flagged_for_review` diz quantos foram, por dia.')]
    #[Response(['data' => ['id' => 'uuid', 'timezone' => 'America/Sao_Paulo', 'opening_time' => '09:00', 'closing_time' => '19:00', 'business_hours' => self::BUSINESS_HOURS_EXAMPLE, 'flagged_for_review' => [['weekday' => 0, 'count' => 3]]]], status: 200)]
    public function update(UpdateClinicSettingsRequest $request): JsonResponse
    {
        $result = $this->service->update($request->user(), $request->validated());

        return response()->json([
            'data' => (new ClinicSettingsResource($result->clinic))
                ->withFlaggedForReview($result->flaggedForReview),
        ]);
    }
}
