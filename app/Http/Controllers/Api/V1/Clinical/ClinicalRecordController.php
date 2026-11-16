<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Clinical;

use App\Http\Controllers\Controller;
use App\Http\Requests\Clinical\StoreAddendumRequest;
use App\Http\Requests\Clinical\StoreClinicalRecordRequest;
use App\Http\Requests\Clinical\UpdateClinicalRecordRequest;
use App\Http\Resources\AddendumResource;
use App\Http\Resources\ClinicalRecordResource;
use App\Http\Resources\FinalizedClinicalRecordResource;
use App\Models\Appointment;
use App\Models\ClinicalRecord;
use App\Services\Clinical\ClinicalRecordService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\ResponseField;

#[Group('Prontuário', 'Registro da evolução clínica do paciente')]
class ClinicalRecordController extends Controller
{
    private const FINALIZED_EXAMPLE = [
        'id' => '01a13b6d-c3cf-71bb-b96f-3777453cf010',
        'appointment_id' => '01a13b6d-c3cf-71bb-b96f-3777453cf001',
        'client_id' => '01a13b6d-c3cf-71bb-b96f-3777453cf002',
        'professional_id' => '01a13b6d-c3cf-71bb-b96f-3777453cf003',
        'notes' => 'Pele hidratada, sem intercorrências.',
        'skin_observations' => ['hidratada'],
        'applied_products' => ['Ácido hialurônico'],
        'status' => 'finalized',
        'finalized_at' => '2026-10-28T14:05:00.000000Z',
        'photos' => [],
        'addenda' => [],
        'created_at' => '2026-10-28T13:10:00.000000Z',
        'updated_at' => '2026-10-28T14:05:00.000000Z',
        'commission' => [
            'professional' => ['id' => '01a13b6d-c3cf-71bb-b96f-3777453cf003', 'name' => 'Ana Lima'],
            'amount' => '25.00',
        ],
    ];

    public function __construct(
        private readonly ClinicalRecordService $service,
    ) {}

    #[Endpoint('Criar prontuário', 'Registra a evolução clínica de um atendimento (in_progress ou completed)')]
    #[Response(['data' => []], status: 201)]
    #[Response(['error' => true, 'code' => 'RESOURCE_CONFLICT'], status: 409)]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => 'Os dados fornecidos são inválidos.', 'details' => ['skin_observations' => ['O campo skin observations deve ser uma lista.']]], status: 422, description: 'skin_observations ou applied_products que não é lista (objeto com chaves) ou passa de 50 itens')]
    public function store(StoreClinicalRecordRequest $request, Appointment $appointment): JsonResponse
    {
        $record = $this->service->createForAppointment($request->user(), $appointment, $request->validated());

        return response()->json(['data' => new ClinicalRecordResource($record)], 201);
    }

    #[Endpoint('Atualizar prontuário', 'Atualiza a evolução clínica de um prontuário em rascunho (finalizado é imutável)')]
    #[Response(['data' => []], status: 200)]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => 'Os dados fornecidos são inválidos.', 'details' => ['skin_observations' => ['O campo skin observations deve ser uma lista.']]], status: 422, description: 'skin_observations ou applied_products que não é lista (objeto com chaves) ou passa de 50 itens')]
    public function update(UpdateClinicalRecordRequest $request, ClinicalRecord $record): JsonResponse
    {
        $updated = $this->service->update($request->user(), $record->id, $request->validated());

        return response()->json(['data' => new ClinicalRecordResource($updated)]);
    }

    #[Endpoint('Finalizar prontuário', 'Torna o prontuário imutável e conclui o atendimento; exige a evolução da sessão. Quando a clínica trabalha com comissão e o plano cobre o módulo financeiro na data do atendimento, lança a comissão da profissional do atendimento e a devolve em commission. commission sai null, com a chave presente, quando nenhuma comissão foi lançada. commission.amount (string decimal) sai null, com a chave presente, para quem não tem financial.view-reports nem é a profissional da comissão com financial.view-own-commissions')]
    #[Response(['data' => self::FINALIZED_EXAMPLE], status: 200)]
    #[Response(['data' => [...self::FINALIZED_EXAMPLE, 'commission' => null]], status: 200, description: 'clínica sem comissão, plano sem o módulo financeiro na data do atendimento, ou prontuário sem agendamento')]
    #[ResponseField('data.commission', 'object', 'Comissão lançada pelo atendimento; null quando nenhuma foi lançada', nullable: true)]
    #[ResponseField('data.commission.professional', 'object', 'Profissional do atendimento, com id e name')]
    #[ResponseField('data.commission.amount', 'string', 'Valor lançado, string decimal; null para quem não pode ver o valor', nullable: true)]
    #[Response(['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => 'Os dados fornecidos são inválidos.', 'details' => ['notes' => ['Registre a evolução da sessão antes de finalizar.']]], status: 422, description: 'prontuário sem evolução')]
    public function finalize(Request $request, ClinicalRecord $record): JsonResponse
    {
        $finalized = $this->service->finalize($request->user(), $record->id);

        return response()->json(['data' => new FinalizedClinicalRecordResource($finalized)]);
    }

    #[Endpoint('Adicionar adendo', 'Complementa um prontuário finalizado sem alterar o registro original')]
    #[Response(['data' => []], status: 201)]
    public function storeAddendum(StoreAddendumRequest $request, ClinicalRecord $record): JsonResponse
    {
        $addendum = $this->service->addAddendum($request->user(), $record->id, $request->validated()['notes']);

        return response()->json(['data' => new AddendumResource($addendum)], 201);
    }
}
