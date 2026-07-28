<?php

declare(strict_types=1);

namespace App\Services\Appointment;

use App\Exceptions\ResourceConflictException;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\User;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\ProcedureRepositoryInterface;
use App\Repositories\Contracts\RoomRepositoryInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Agendamento pela recepção/administração com validação simultânea de
 * profissional, sala e equipamento.
 */
class AppointmentSchedulingService
{
    /** Granularidade da grade de slots sugeridos (minutos). */
    private const SLOT_STEP_MINUTES = 30;

    /** Antecedência mínima para criar um agendamento (horas). */
    private const MIN_ADVANCE_HOURS = 1;

    /** Quantos horários alternativos sugerir no corpo do conflito. */
    private const MAX_SUGGESTIONS = 3;

    /** Cancelamento com menos antecedência que isto é marcado como tardio (horas). */
    private const LATE_CANCELLATION_HOURS = 2;

    public function __construct(
        private readonly AppointmentRepositoryInterface $appointments,
        private readonly ProcedureRepositoryInterface $procedures,
        private readonly RoomRepositoryInterface $rooms,
        private readonly ClinicRepositoryInterface $clinics,
        private readonly ProcedureRoomCompatibility $roomCompatibility,
    ) {}

    /**
     * Cria um agendamento validando profissional + sala + equipamento.
     *
     * A verificação prévia rejeita o conflito já visível e devolve qual recurso
     * está ocupado. Contra concorrência quem garante são as constraints de
     * sobreposição do banco: o FOR UPDATE da verificação não trava nada quando
     * o horário está livre, porque não há linha existente para travar.
     *
     * @param array{
     *     client_id: string,
     *     professional_id: string,
     *     procedure_id: string,
     *     room_id: string,
     *     starts_at: string,
     *     notes?: string|null
     * } $data
     *
     * @throws ValidationException
     * @throws ResourceConflictException
     */
    public function create(User $actor, array $data): Appointment
    {
        $clinicId = $actor->clinic_id;

        $procedure = $this->procedures->findActiveForClinic($clinicId, $data['procedure_id'])
            ?? throw ValidationException::withMessages([
                'procedure_id' => ['Procedimento não encontrado ou inativo.'],
            ]);

        if (! $this->rooms->findActiveForClinic($clinicId, $data['room_id'])) {
            throw ValidationException::withMessages([
                'room_id' => ['Sala não encontrada ou inativa.'],
            ]);
        }

        $clinic = $this->clinic($clinicId);

        // O horário pedido é interpretado no fuso da clínica, como o dia em
        // `availability()`: quem agenda raciocina no relógio da recepção. String
        // com offset vale pelo offset; sem offset, é hora local. A normalização
        // para UTC não é cosmética: a coluna é `timestamp` sem fuso e o Eloquent
        // grava o relógio de parede do Carbon, então um valor ainda deslocado
        // seria persistido — e comparado em `hasOverlap` — com o fuso perdido.
        $startsAt = Carbon::parse($data['starts_at'], $clinic->timezone)->utc();

        if ($startsAt->lt(now()->addHours(self::MIN_ADVANCE_HOURS))) {
            throw ValidationException::withMessages([
                'starts_at' => ['O agendamento deve ter no mínimo 1 hora de antecedência.'],
            ]);
        }

        // Término calculado a partir da duração do procedimento.
        $endsAt = $startsAt->copy()->addMinutes($procedure->duration_minutes);

        $this->assertWithinBusinessHours($clinic, $startsAt, $endsAt);

        $this->assertResourcesCompatible($clinicId, $procedure, $data['professional_id'], $data['room_id']);

        try {
            return DB::transaction(function () use ($clinicId, $data, $procedure, $startsAt, $endsAt): Appointment {
                $this->assertResourcesAvailable(
                    clinicId: $clinicId,
                    professionalId: $data['professional_id'],
                    roomId: $data['room_id'],
                    equipmentId: $procedure->equipment_id,
                    startsAt: $startsAt,
                    endsAt: $endsAt,
                );

                try {
                    return $this->appointments->create([
                        'clinic_id' => $clinicId,
                        'client_id' => $data['client_id'],
                        'professional_id' => $data['professional_id'],
                        'procedure_id' => $procedure->id,
                        'room_id' => $data['room_id'],
                        'equipment_id' => $procedure->equipment_id,
                        'starts_at' => $startsAt,
                        'ends_at' => $endsAt,
                        'status' => Appointment::STATUS_PENDING,
                        'price' => $procedure->price,
                        'notes' => $data['notes'] ?? null,
                    ]);
                } catch (QueryException $e) {
                    throw ResourceConflictException::fromOverlapViolation($e) ?? $e;
                }
            });
        } catch (ResourceConflictException $e) {
            // Tanto a verificação prévia quanto a violação de constraint chegam
            // aqui; anexa as alternativas num único ponto, fora da transação já
            // revertida.
            throw $e->withSuggestions(
                $this->nextFreeSlots($clinic, $data['professional_id'], $procedure, $data['room_id'], $startsAt)
            );
        }
    }

    /**
     * Lista os agendamentos da agenda em um intervalo (dia ou semana),
     * opcionalmente filtrados por profissional, com relações carregadas.
     *
     * @return Collection<int, Appointment>
     */
    public function list(User $actor, string $from, ?string $to = null, ?string $professionalId = null): Collection
    {
        $start = Carbon::parse($from)->startOfDay();
        $end = Carbon::parse($to ?? $from)->endOfDay();

        return $this->appointments->listForRange($actor->clinic_id, $start, $end, $professionalId);
    }

    /**
     * Slots livres do dia considerando os três recursos (profissional,
     * equipamento do procedimento e ao menos uma sala ativa disponível).
     *
     * @return list<string> horários de início em ISO 8601
     *
     * @throws ValidationException
     */
    public function availability(User $actor, string $professionalId, string $procedureId, string $date): array
    {
        $clinicId = $actor->clinic_id;

        $procedure = $this->procedures->findActiveForClinic($clinicId, $procedureId)
            ?? throw ValidationException::withMessages([
                'procedure_id' => ['Procedimento não encontrado ou inativo.'],
            ]);

        $clinic = $this->clinic($clinicId);

        // O dia consultado é interpretado no fuso da clínica (a janela é local).
        $day = Carbon::parse($date, $clinic->timezone)->startOfDay();

        // Disponibilidade da grade: livre se qualquer sala ativa comporta o slot.
        return $this->freeSlotsForDay($clinic, $professionalId, $procedure, $day, $this->rooms->activeIds($clinicId));
    }

    /**
     * Resolve a clínica do ator para ler a janela de funcionamento (fuso,
     * abertura e fechamento).
     *
     * @throws ModelNotFoundException
     */
    private function clinic(string $clinicId): Clinic
    {
        return $this->clinics->find($clinicId) ?? throw new ModelNotFoundException;
    }

    /**
     * Próximos horários livres do dia a partir do horário solicitado, para
     * oferecer alternativas quando a criação falha por conflito. Diferente da
     * grade, restringe à sala escolhida — assim toda sugestão é reservável com
     * os mesmos recursos do formulário e o próprio horário em conflito nunca é
     * sugerido. Devolve no máximo os primeiros três; dia sem vaga resulta em
     * lista vazia.
     *
     * @return list<string> horários de início em ISO 8601
     */
    private function nextFreeSlots(Clinic $clinic, string $professionalId, Procedure $procedure, string $roomId, Carbon $startsAt): array
    {
        $day = $startsAt->copy()->setTimezone($clinic->timezone)->startOfDay();

        $slots = $this->freeSlotsForDay($clinic, $professionalId, $procedure, $day, [$roomId]);

        $upcoming = array_values(array_filter(
            $slots,
            fn (string $iso): bool => Carbon::parse($iso)->gte($startsAt),
        ));

        return array_slice($upcoming, 0, self::MAX_SUGGESTIONS);
    }

    /**
     * Varre o dia na granularidade da grade e devolve os horários em que o
     * profissional, o equipamento e ao menos uma das salas informadas estão
     * livres, respeitando a janela de funcionamento e a antecedência mínima.
     *
     * @param  list<string>  $roomIds  salas candidatas — uma única quando a
     *                                 disponibilidade é restrita à sala escolhida
     * @return list<string> horários de início em ISO 8601
     */
    private function freeSlotsForDay(Clinic $clinic, string $professionalId, Procedure $procedure, Carbon $day, array $roomIds): array
    {
        $busy = $this->appointments->activeBetween(
            $clinic->id,
            $day->copy()->utc(),
            $day->copy()->endOfDay()->utc(),
        );

        $slots = [];
        $cursor = $day->copy()->setTimeFromTimeString($clinic->opening_time);
        $lastStart = $day->copy()->setTimeFromTimeString($clinic->closing_time)
            ->subMinutes($procedure->duration_minutes);
        $minStart = now()->addHours(self::MIN_ADVANCE_HOURS);

        while ($cursor->lte($lastStart)) {
            $slotStart = $cursor->copy();
            $slotEnd = $slotStart->copy()->addMinutes($procedure->duration_minutes);

            if ($slotStart->gte($minStart)
                && $this->slotIsFree($busy, $roomIds, $professionalId, $procedure->equipment_id, $slotStart, $slotEnd)
            ) {
                $slots[] = $slotStart->toIso8601String();
            }

            $cursor->addMinutes(self::SLOT_STEP_MINUTES);
        }

        return $slots;
    }

    /**
     * Cancela o agendamento com motivo, marcando quando o cancelamento é tardio.
     *
     * @throws ModelNotFoundException
     * @throws ValidationException
     */
    public function cancel(User $actor, string $id, string $reason): Appointment
    {
        $appointment = $this->appointments->findForClinic($actor->clinic_id, $id)
            ?? throw new ModelNotFoundException;

        if (! $appointment->isCancellable()) {
            throw ValidationException::withMessages([
                'status' => ['Apenas agendamentos pendentes ou confirmados podem ser cancelados.'],
            ]);
        }

        $appointment->update([
            'status' => Appointment::STATUS_CANCELLED,
            'cancelled_at' => now(),
            'cancellation_reason' => $reason,
            'late_cancellation' => now()->diffInHours($appointment->starts_at, false) < self::LATE_CANCELLATION_HOURS,
        ]);

        return $appointment->fresh();
    }

    /**
     * Inicia o atendimento, movendo o agendamento para 'in_progress' (habilita
     * o acesso ao prontuário).
     *
     * @throws ModelNotFoundException
     * @throws ValidationException
     */
    public function checkIn(User $actor, string $id): Appointment
    {
        $appointment = $this->appointments->findForClinic($actor->clinic_id, $id)
            ?? throw new ModelNotFoundException;

        if (! $appointment->isCheckInable()) {
            throw ValidationException::withMessages([
                'status' => ['Apenas agendamentos pendentes ou confirmados podem iniciar atendimento.'],
            ]);
        }

        $appointment->update(['status' => Appointment::STATUS_IN_PROGRESS]);

        return $appointment->fresh()->load(['client', 'professional', 'procedure', 'room']);
    }

    /**
     * Recusa horário fora da janela de funcionamento da clínica. A janela é
     * local: `opening_time` e `closing_time` valem no fuso da clínica, não no do
     * servidor, então o intervalo é convertido antes da comparação. O
     * atendimento precisa começar depois da abertura e terminar até o
     * fechamento — o que também barra quem atravessa a virada do dia.
     *
     * @throws ValidationException
     */
    private function assertWithinBusinessHours(Clinic $clinic, Carbon $startsAt, Carbon $endsAt): void
    {
        $localStart = $startsAt->copy()->setTimezone($clinic->timezone);
        $localEnd = $endsAt->copy()->setTimezone($clinic->timezone);

        $opening = $localStart->copy()->setTimeFromTimeString($clinic->opening_time);
        $closing = $localStart->copy()->setTimeFromTimeString($clinic->closing_time);

        if ($localStart->lt($opening) || $localEnd->gt($closing)) {
            throw ValidationException::withMessages([
                'starts_at' => [sprintf(
                    'O atendimento precisa ocorrer dentro do horário de funcionamento da clínica (%s às %s).',
                    $opening->format('H:i'),
                    $closing->format('H:i'),
                )],
            ]);
        }
    }

    /**
     * Recusa profissional e sala que o procedimento não aceita. O agendamento
     * só admite a combinação que os lookups do formulário oferecem: o
     * profissional precisa estar habilitado ao procedimento e a sala precisa
     * abrigar o equipamento que ele exige.
     *
     * @throws ValidationException
     */
    private function assertResourcesCompatible(
        string $clinicId,
        Procedure $procedure,
        string $professionalId,
        string $roomId,
    ): void {
        if (! $this->procedures->hasActiveProfessional($procedure, $professionalId)) {
            throw ValidationException::withMessages([
                'professional_id' => ['O profissional selecionado não realiza este procedimento.'],
            ]);
        }

        if (! $this->roomCompatibility->accepts($clinicId, $procedure, $roomId)) {
            throw ValidationException::withMessages([
                'room_id' => ['A sala selecionada não é compatível com o equipamento exigido pelo procedimento.'],
            ]);
        }
    }

    /**
     * Valida os três recursos sob lock pessimista, lançando o conflito na ordem
     * profissional → sala → equipamento.
     *
     * @throws ResourceConflictException
     */
    private function assertResourcesAvailable(
        string $clinicId,
        string $professionalId,
        string $roomId,
        ?string $equipmentId,
        Carbon $startsAt,
        Carbon $endsAt,
    ): void {
        if ($this->appointments->hasOverlap($clinicId, 'professional_id', $professionalId, $startsAt, $endsAt, lock: true)) {
            throw new ResourceConflictException('O profissional já possui um agendamento nesse horário.', 'professional');
        }

        if ($this->appointments->hasOverlap($clinicId, 'room_id', $roomId, $startsAt, $endsAt, lock: true)) {
            throw new ResourceConflictException('A sala já está ocupada nesse horário.', 'room');
        }

        if ($equipmentId !== null
            && $this->appointments->hasOverlap($clinicId, 'equipment_id', $equipmentId, $startsAt, $endsAt, lock: true)
        ) {
            throw new ResourceConflictException('O equipamento necessário está em uso nesse horário.', 'equipment');
        }
    }

    /**
     * Um slot está livre quando o profissional e o equipamento (se houver) não
     * têm sobreposição e existe ao menos uma sala ativa sem sobreposição.
     *
     * @param  Collection<int, Appointment>  $busy
     * @param  list<string>  $roomIds
     */
    private function slotIsFree(
        Collection $busy,
        array $roomIds,
        string $professionalId,
        ?string $equipmentId,
        Carbon $slotStart,
        Carbon $slotEnd,
    ): bool {
        $overlapping = $busy->filter(
            fn (Appointment $a): bool => $a->overlaps($slotStart, $slotEnd)
        );

        $professionalBusy = $overlapping->contains(
            fn (Appointment $a): bool => $a->professional_id === $professionalId
        );

        if ($professionalBusy) {
            return false;
        }

        if ($equipmentId !== null && $overlapping->contains(
            fn (Appointment $a): bool => $a->equipment_id === $equipmentId
        )) {
            return false;
        }

        $occupiedRoomIds = $overlapping->pluck('room_id')->filter()->all();

        return count(array_diff($roomIds, $occupiedRoomIds)) > 0;
    }
}
