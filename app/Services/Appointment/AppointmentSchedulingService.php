<?php

declare(strict_types=1);

namespace App\Services\Appointment;

use App\Exceptions\ResourceConflictException;
use App\Models\Appointment;
use App\Models\User;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use App\Repositories\Contracts\ProcedureRepositoryInterface;
use App\Repositories\Contracts\RoomRepositoryInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * US-BE-007 — Agendamento pela recepção/administração com validação simultânea
 * de profissional, sala e equipamento.
 */
class AppointmentSchedulingService
{
    /** Janela de funcionamento considerada no cálculo de disponibilidade. */
    private const BUSINESS_START_HOUR = 8;

    private const BUSINESS_END_HOUR = 18;

    /** Granularidade da grade de slots sugeridos (minutos). */
    private const SLOT_STEP_MINUTES = 30;

    /** RN01 — antecedência mínima para criar um agendamento (horas). */
    private const MIN_ADVANCE_HOURS = 1;

    /** RN04 — cancelamento com menos disso é marcado como tardio (horas). */
    private const LATE_CANCELLATION_HOURS = 2;

    /** SQLSTATE do PostgreSQL para violação de constraint EXCLUDE. */
    private const EXCLUSION_VIOLATION = '23P01';

    /**
     * Constraint de sobreposição → recurso conflitante e mensagem exibida.
     *
     * @var array<string, array{string, string}>
     */
    private const OVERLAP_CONSTRAINTS = [
        'appointments_professional_no_overlap' => ['professional', 'O profissional já possui um agendamento nesse horário.'],
        'appointments_room_no_overlap' => ['room', 'A sala já está ocupada nesse horário.'],
        'appointments_equipment_no_overlap' => ['equipment', 'O equipamento necessário está em uso nesse horário.'],
    ];

    public function __construct(
        private readonly AppointmentRepositoryInterface $appointments,
        private readonly ProcedureRepositoryInterface $procedures,
        private readonly RoomRepositoryInterface $rooms,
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

        $startsAt = Carbon::parse($data['starts_at']);

        // RN01 — antecedência mínima de 1 hora.
        if ($startsAt->lt(now()->addHours(self::MIN_ADVANCE_HOURS))) {
            throw ValidationException::withMessages([
                'starts_at' => ['O agendamento deve ter no mínimo 1 hora de antecedência.'],
            ]);
        }

        // RN02 — término calculado a partir da duração do procedimento.
        $endsAt = $startsAt->copy()->addMinutes($procedure->duration_minutes);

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
                throw $this->conflictFromOverlapConstraint($e);
            }
        });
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
     * CA05 — slots livres do dia considerando os 3 recursos (profissional,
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

        $day = Carbon::parse($date)->startOfDay();
        $dayEnd = $day->copy()->endOfDay();

        $busy = $this->appointments->activeBetween($clinicId, $day, $dayEnd);
        $roomIds = $this->rooms->activeIds($clinicId);

        $slots = [];
        $cursor = $day->copy()->setTime(self::BUSINESS_START_HOUR, 0);
        $lastStart = $day->copy()->setTime(self::BUSINESS_END_HOUR, 0)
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
     * CA06 — cancela o agendamento com motivo; marca cancelamento tardio (RN04).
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
     * CA05 (US-FE-003) — inicia o atendimento, movendo o agendamento para
     * 'in_progress' (habilita o acesso ao prontuário).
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
     * Traduz a violação das constraints de sobreposição no mesmo conflito que a
     * verificação prévia produz. A pré-checagem cobre o caso comum; a constraint
     * só dispara quando duas transações simultâneas passam por ela e o banco
     * rejeita a segunda inserção.
     */
    private function conflictFromOverlapConstraint(QueryException $e): ResourceConflictException
    {
        if ($e->getCode() !== self::EXCLUSION_VIOLATION) {
            throw $e;
        }

        foreach (self::OVERLAP_CONSTRAINTS as $constraint => [$resource, $message]) {
            if (str_contains($e->getMessage(), $constraint)) {
                return new ResourceConflictException($message, $resource);
            }
        }

        throw $e;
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
