<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Appointment;

use App\Http\Controllers\Controller;
use App\Http\Requests\Appointment\ConfirmAppointmentRequest;
use App\Http\Requests\Appointment\ShowAppointmentConfirmationRequest;
use App\Http\Resources\AppointmentConfirmationResource;
use App\Services\Appointment\AppointmentConfirmationService;
use Illuminate\Http\JsonResponse;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\Unauthenticated;

#[Group('Confirmação de presença', 'Confirmação pública do atendimento pelo link do lembrete por e-mail, sem login')]
#[Unauthenticated]
class AppointmentConfirmationController extends Controller
{
    private const SUMMARY = [
        'starts_at' => '2026-11-04T14:00:00-03:00',
        'timezone' => 'America/Sao_Paulo',
        'clinic' => ['name' => 'Clínica Exemplo'],
    ];

    private const LINK_INVALID = ['error' => true, 'code' => 'CONFIRMATION_LINK_INVALID', 'message' => 'Este link não é válido. Confira se abriu o endereço completo do e-mail ou fale com a clínica.'];

    private const APPOINTMENT_CANCELLED = ['error' => true, 'code' => 'CONFIRMATION_APPOINTMENT_CANCELLED', 'message' => 'Este atendimento foi cancelado. Para remarcar, fale com a clínica.'];

    private const LINK_EXPIRED = ['error' => true, 'code' => 'CONFIRMATION_LINK_EXPIRED', 'message' => 'Este link expirou.'];

    private const UNDER_REVIEW = ['error' => true, 'code' => 'CONFIRMATION_UNDER_REVIEW', 'message' => 'Este horário precisa ser revisto pela clínica. Aguarde o contato dela.'];

    private const TOO_MANY_REQUESTS = ['error' => true, 'code' => 'TOO_MANY_REQUESTS', 'message' => 'Muitas tentativas. Aguarde alguns instantes e tente de novo.'];

    private const TOO_MANY_REQUESTS_RULE = 'Teto de 20 por hora por token e de 30 por minuto e 200 por hora por IP, compartilhado entre consulta e confirmação. O cabeçalho Retry-After diz quantos segundos esperar.';

    private const TOKEN_MISSING = ['error' => true, 'code' => 'VALIDATION_ERROR', 'message' => 'Os dados fornecidos são inválidos.', 'details' => ['token' => ['O link de confirmação é obrigatório.']]];

    public function __construct(
        private readonly AppointmentConfirmationService $confirmation,
    ) {}

    #[Endpoint('Consultar a confirmação de presença', 'Resumo do atendimento antes do clique: status pending (mostra o botão) ou confirmed (já confirmado). starts_at vem com o offset do fuso da clínica. Não altera nada. Ordem de avaliação: token, cancelado, já confirmado, expirado (agora a partir do início ou atendimento iniciado, concluído ou com falta), em revisão (pendente marcado para a clínica rever), pendente.')]
    #[Response(['data' => ['status' => 'pending', ...self::SUMMARY]], status: 200)]
    #[Response(self::LINK_INVALID, status: 422, description: 'Token desconhecido ou adulterado.')]
    #[Response(self::APPOINTMENT_CANCELLED, status: 422, description: 'Atendimento cancelado.')]
    #[Response(self::LINK_EXPIRED, status: 422, description: 'O atendimento já começou, ou está em andamento, concluído ou com falta.')]
    #[Response(self::UNDER_REVIEW, status: 422, description: 'Atendimento pendente marcado para revisão pela clínica.')]
    #[Response(self::TOKEN_MISSING, status: 422, description: 'Token ausente ou com mais de 128 caracteres.')]
    #[Response(self::TOO_MANY_REQUESTS, status: 429, description: self::TOO_MANY_REQUESTS_RULE)]
    public function show(ShowAppointmentConfirmationRequest $request): JsonResponse
    {
        $data = $this->confirmation->show($request->validated('token'));

        return response()->json(['data' => new AppointmentConfirmationResource($data)]);
    }

    #[Endpoint('Confirmar presença', 'Confirma o atendimento pendente pelo token do link, com a paciente como autora na trilha de atividade. Repetir não é erro: devolve already_confirmed true. Erros e ordem de avaliação iguais aos da consulta.')]
    #[Response(['data' => ['status' => 'confirmed', ...self::SUMMARY, 'already_confirmed' => false]], status: 200)]
    #[Response(self::LINK_INVALID, status: 422, description: 'Token desconhecido ou adulterado.')]
    #[Response(self::APPOINTMENT_CANCELLED, status: 422, description: 'Atendimento cancelado.')]
    #[Response(self::LINK_EXPIRED, status: 422, description: 'O atendimento já começou, ou está em andamento, concluído ou com falta.')]
    #[Response(self::UNDER_REVIEW, status: 422, description: 'Atendimento pendente marcado para revisão pela clínica.')]
    #[Response(self::TOKEN_MISSING, status: 422, description: 'Token ausente ou com mais de 128 caracteres.')]
    #[Response(self::TOO_MANY_REQUESTS, status: 429, description: self::TOO_MANY_REQUESTS_RULE)]
    public function store(ConfirmAppointmentRequest $request): JsonResponse
    {
        $data = $this->confirmation->confirm($request->validated('token'));

        return response()->json(['data' => new AppointmentConfirmationResource($data)]);
    }
}
