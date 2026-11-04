<?php

declare(strict_types=1);

namespace App\Services\Appointment;

use App\DTOs\Appointment\ConflictingReservation;
use App\DTOs\Appointment\UnfinishedAppointmentsData;
use App\Enums\AppointmentStatus;
use App\Enums\ConflictBlockedOperation;
use App\Enums\PermissionName;
use App\Enums\ResourceConflictKind;
use App\Exceptions\ResourceConflictException;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Equipment;
use App\Models\MaintenanceWindow;
use App\Models\Procedure;
use App\Models\ProfessionalAbsence;
use App\Models\Room;
use App\Models\User;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\ConflictBlockedEventRepositoryInterface;
use App\Repositories\Contracts\MaintenanceWindowRepositoryInterface;
use App\Repositories\Contracts\ProcedureRepositoryInterface;
use App\Repositories\Contracts\ProfessionalAbsenceRepositoryInterface;
use App\Repositories\Contracts\RoomRepositoryInterface;
use App\Support\DayPeriod;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use LogicException;
use Throwable;

/**
 * Agendamento pela recepção/administração com validação simultânea de
 * profissional, sala e equipamento.
 */
class AppointmentSchedulingService
{
    /** Granularidade da grade de slots sugeridos (minutos). */
    private const SLOT_STEP_MINUTES = 30;

    /** Quantos horários alternativos sugerir no corpo do conflito. */
    private const MAX_SUGGESTIONS = 3;

    /** Cancelamento com menos antecedência que isto é marcado como tardio (horas). */
    private const LATE_CANCELLATION_HOURS = 2;

    /** Quanto tempo depois do término o atendimento em andamento passa a contar como não finalizado (minutos). */
    private const UNFINISHED_TOLERANCE_MINUTES = 60;

    /** Quantos atendimentos não finalizados a lista devolve; o total conta todos. */
    private const UNFINISHED_LIMIT = 50;

    public function __construct(
        private readonly AppointmentRepositoryInterface $appointments,
        private readonly ProcedureRepositoryInterface $procedures,
        private readonly RoomRepositoryInterface $rooms,
        private readonly ClinicRepositoryInterface $clinics,
        private readonly ProcedureRoomCompatibility $roomCompatibility,
        private readonly AppointmentTimeRules $timeRules,
        private readonly OnlineBookingRules $onlineBooking,
        private readonly MaintenanceWindowRepositoryInterface $maintenance,
        private readonly ProfessionalAssignmentRules $assignment,
        private readonly ProfessionalAbsenceRepositoryInterface $absences,
        private readonly AppointmentResourceReservation $reservation,
        private readonly ConflictBlockedEventRepositoryInterface $conflictsBlocked,
    ) {}

    /**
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

        return $this->reserve($actor, $data, null, fn (AppointmentPlan $plan): Appointment => $this->appointments->create([
            'clinic_id' => $clinicId,
            'client_id' => $data['client_id'],
            'professional_id' => $data['professional_id'],
            'procedure_id' => $plan->procedure->id,
            'room_id' => $data['room_id'],
            'starts_at' => $plan->startsAt,
            'ends_at' => $plan->endsAt,
            'status' => AppointmentStatus::Pending,
            'price' => $plan->procedure->price,
            'notes' => $data['notes'] ?? null,
        ], $plan->equipmentIds));
    }

    /**
     * @param array{
     *     professional_id: string,
     *     procedure_id: string,
     *     room_id: string,
     *     starts_at: string,
     *     notes?: string|null
     * } $data
     *
     * @throws ModelNotFoundException
     * @throws ValidationException
     * @throws ResourceConflictException
     */
    public function update(User $actor, string $id, array $data): Appointment
    {
        return $this->reserve($actor, $data, $id, function (AppointmentPlan $plan, Appointment $appointment) use ($data): Appointment {
            $rescheduled = $appointment->starts_at->ne($plan->startsAt);

            return $this->appointments->update($appointment, [
                'professional_id' => $data['professional_id'],
                'procedure_id' => $plan->procedure->id,
                'room_id' => $data['room_id'],
                'starts_at' => $plan->startsAt,
                'ends_at' => $plan->endsAt,
                'price' => $plan->procedure->price,
                'notes' => $data['notes'] ?? null,
                'status' => $rescheduled ? AppointmentStatus::Pending : $appointment->status,
                'review_reason' => $rescheduled ? null : $appointment->review_reason,
            ], $plan->equipmentIds);
        });
    }

    /**
     * @param array{
     *     professional_id: string,
     *     procedure_id: string,
     *     room_id: string,
     *     starts_at: string
     * } $data
     * @param  Appointment|null  $current  o agendamento editado; o que ele mantém dispensa
     *                                     antecedência, recusa de inativo e de ausência
     *
     * @throws ModelNotFoundException
     * @throws ValidationException
     */
    private function plan(string $clinicId, array $data, ?Appointment $current = null): AppointmentPlan
    {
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

        $startsAt = $this->timeRules->parse($clinic, $data['starts_at']);

        if ($current === null || ($startsAt->ne($current->starts_at) && $startsAt->isFuture())) {
            $this->timeRules->assertMinimumAdvance($startsAt);
        }

        $endsAt = $startsAt->copy()->addMinutes($procedure->duration_minutes);

        $this->timeRules->assertWithinBusinessHours($clinic, $startsAt, $endsAt);

        $assigning = $current === null || strcasecmp($current->professional_id, $data['professional_id']) !== 0;

        if ($assigning) {
            $this->assignment->assertActive($clinicId, $data['professional_id']);
        }

        $this->assertResourcesCompatible($clinicId, $procedure, $data['professional_id'], $data['room_id']);

        if ($assigning || $startsAt->ne($current->starts_at) || $endsAt->ne($current->ends_at)) {
            $this->assignment->assertNotAbsent($clinicId, $data['professional_id'], $startsAt, $endsAt);
        }

        return new AppointmentPlan($clinic, $procedure, $this->procedures->equipmentIds($procedure), $startsAt, $endsAt);
    }

    /**
     * @param array{
     *     professional_id: string,
     *     procedure_id: string,
     *     room_id: string,
     *     starts_at: string
     * } $data
     * @param  string|null  $editingId  agendamento editado, que não conflita consigo mesmo
     * @param  callable(AppointmentPlan, Appointment|null): Appointment  $persist
     *
     * @throws ModelNotFoundException
     * @throws ValidationException
     * @throws ResourceConflictException
     */
    private function reserve(User $actor, array $data, ?string $editingId, callable $persist): Appointment
    {
        $clinicId = $actor->clinic_id;
        $plan = null;

        try {
            return DB::transaction(function () use ($clinicId, $data, $editingId, $persist, &$plan): Appointment {
                $current = $editingId === null ? null : $this->editable($clinicId, $editingId);

                [$plan, $current] = $this->lockResources($clinicId, $data, $current);

                return $this->reservation->reserve(
                    professionalId: $data['professional_id'],
                    roomIds: [$data['room_id']],
                    plan: $plan,
                    ignoreId: $editingId,
                    persist: fn (): Appointment => $persist($plan, $current),
                );
            });
        } catch (ResourceConflictException $e) {
            $conflict = $this->identified($e, $plan, $data, $editingId)->withSuggestions(
                $this->nextFreeSlots($plan, $data['professional_id'], $data['room_id'], $editingId)
            );

            $this->recordBlocked(
                $actor,
                $conflict,
                $plan,
                $editingId === null ? ConflictBlockedOperation::Create : ConflictBlockedOperation::Update,
            );

            throw $conflict;
        }
    }

    // O registro alimenta só o painel: se falhar, quem pediu continua recebendo o conflito com as sugestões.
    private function recordBlocked(User $actor, ResourceConflictException $conflict, AppointmentPlan $plan, ConflictBlockedOperation $operation): void
    {
        $kind = $conflict->conflict ?? throw new LogicException('Conflito sem tipo não vem da reserva da agenda.');

        try {
            $this->conflictsBlocked->record(
                $plan->clinic->id,
                $actor->id,
                $operation,
                $kind,
                $conflict->resource?->id,
                $plan->startsAt,
            );
        } catch (Throwable $e) {
            Log::error('A recusa da agenda por conflito de recurso não foi registrada.', [
                'clinic_id' => $plan->clinic->id,
                'operation' => $operation->value,
                'kind' => $kind->value,
                'exception' => $e,
            ]);
        }
    }

    /**
     * @param array{
     *     professional_id: string,
     *     room_id: string
     * } $data
     */
    private function identified(ResourceConflictException $e, AppointmentPlan $plan, array $data, ?string $editingId): ResourceConflictException
    {
        if ($e->conflict === null) {
            return $e;
        }

        $resource = $e->resource
            ?? $this->reservation->conflictOf($e->conflict, $data['professional_id'], $data['room_id'], $plan, $editingId);

        return $resource === null
            ? $e
            : $e->blockedBy($resource, $this->conflictMessage($e->conflict, $resource, $plan->clinic->timezone));
    }

    private function conflictMessage(ResourceConflictKind $kind, ConflictingReservation $resource, string $timezone): string
    {
        $from = $resource->startsAt->copy()->setTimezone($timezone)->format('H:i');
        $until = $resource->endsAt->copy()->setTimezone($timezone)->format('H:i');

        return match ($kind) {
            ResourceConflictKind::Professional => "{$resource->name} já tem um agendamento das {$from} às {$until}.",
            ResourceConflictKind::Room => "{$resource->name} está ocupada das {$from} às {$until}.",
            ResourceConflictKind::Equipment => "{$resource->name} está reservado das {$from} às {$until}.",
            ResourceConflictKind::Appointments, ResourceConflictKind::OnboardingStep => throw new LogicException("Conflito {$kind->value} não vem da reserva da agenda."),
        };
    }

    /**
     * @param array{
     *     professional_id: string,
     *     procedure_id: string,
     *     room_id: string,
     *     starts_at: string
     * } $data
     * @return array{0: AppointmentPlan, 1: Appointment|null}
     *
     * @throws ModelNotFoundException
     * @throws ValidationException
     */
    private function lockResources(string $clinicId, array $data, ?Appointment $beforeLock): array
    {
        do {
            DB::beginTransaction();
            $settled = false;

            try {
                $this->reservation->lockProfessionalAndRooms(
                    $data['professional_id'],
                    array_values(array_filter([$data['room_id'], $beforeLock?->room_id])),
                );

                $plan = $this->plan($clinicId, $data, $beforeLock);

                $this->reservation->lockEquipment($plan->equipmentIds);

                $afterLock = $beforeLock === null ? null : $this->editable($clinicId, $beforeLock->id, lock: true);
                $settled = $afterLock === null || $this->plannedOnSameState($beforeLock, $afterLock);
            } finally {
                if ($settled) {
                    DB::commit();
                } else {
                    DB::rollBack();
                }
            }

            $beforeLock = $afterLock;
        } while (! $settled);

        return [$plan, $afterLock];
    }

    private function plannedOnSameState(Appointment $beforeLock, Appointment $afterLock): bool
    {
        return $afterLock->room_id === $beforeLock->room_id
            && $afterLock->professional_id === $beforeLock->professional_id
            && $afterLock->starts_at->eq($beforeLock->starts_at)
            && $afterLock->ends_at->eq($beforeLock->ends_at);
    }

    /**
     * @throws ModelNotFoundException
     * @throws ValidationException
     */
    private function editable(string $clinicId, string $id, bool $lock = false): Appointment
    {
        $appointment = $this->appointments->findForClinic($clinicId, $id, $lock)
            ?? throw new ModelNotFoundException;

        $this->assertEditable($appointment);

        return $appointment;
    }

    /**
     * @return Collection<int, Appointment>
     */
    public function list(User $actor, string $from, ?string $to = null, ?string $professionalId = null): Collection
    {
        $clinic = $this->clinic($actor->clinic_id);

        $start = DayPeriod::on($from, $clinic->timezone)->start;
        $end = DayPeriod::on($to ?? $from, $clinic->timezone)->end();

        return $this->appointments->listForRange($clinic->id, $start, $end, $this->agendaRestrictedTo($actor) ?? $professionalId);
    }

    /**
     * @throws ModelNotFoundException
     */
    public function show(User $actor, string $id): Appointment
    {
        $appointment = $this->appointments->findForClinic($actor->clinic_id, $id)
            ?? throw new ModelNotFoundException;

        $this->ensureVisibleTo($actor, $appointment);

        return $appointment;
    }

    public function unfinished(User $actor): UnfinishedAppointmentsData
    {
        $endedBefore = Carbon::now()->subMinutes(self::UNFINISHED_TOLERANCE_MINUTES);
        $professionalId = $actor->can(PermissionName::MedicalRecordsFullAccess->value) ? null : $actor->id;

        return new UnfinishedAppointmentsData(
            appointments: $this->appointments->inProgressEndedBefore($actor->clinic_id, $endedBefore, $professionalId, self::UNFINISHED_LIMIT),
            total: $this->appointments->countInProgressEndedBefore($actor->clinic_id, $endedBefore, $professionalId),
        );
    }

    /**
     * @return list<string> horários de início em ISO 8601, em UTC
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

        if (! $this->assignment->isActiveProfessionalInClinic($clinicId, $professionalId)) {
            return [];
        }

        $clinic = $this->clinic($clinicId);

        // O dia consultado é interpretado no fuso da clínica (a janela é local).
        $day = Carbon::parse($date, $clinic->timezone)->startOfDay();

        $resources = $this->gridResources($clinicId, $procedure);

        if ($resources === null) {
            return [];
        }

        [$equipmentIds, $roomIds] = $resources;

        return $this->freeSlotsForDay($clinic, $professionalId, $procedure, $equipmentIds, $day, $roomIds);
    }

    /**
     * Horários livres do dia para o cliente agendar sozinho pelo portal.
     *
     * @return list<array{starts_at: string, professional: array{id: string, name: string}}>
     *
     * @throws ValidationException
     */
    public function availabilityForClient(User $client, string $procedureId, string $date): array
    {
        $clinicId = $client->clinic_id;

        $procedure = $this->onlineBooking->resolveProcedure($clinicId, $procedureId);

        $clinic = $this->clinic($clinicId);
        $day = Carbon::parse($date, $clinic->timezone)->startOfDay();

        $window = $this->timeRules->businessWindowFor($clinic, $day);

        if ($window === null) {
            return [];
        }

        $resources = $this->gridResources($clinicId, $procedure);

        if ($resources === null) {
            return [];
        }

        [$equipmentIds, $roomIds] = $resources;
        $occupancy = $this->occupancyOn($clinic, $day);
        $minStart = $this->timeRules->minimumStart();

        /** @var array<string, User> $holderByStart */
        $holderByStart = [];

        foreach ($this->procedures->activeProfessionals($procedure) as $professional) {
            foreach ($this->scanFreeSlots($window, $occupancy, $minStart, $professional->id, $procedure, $equipmentIds, $roomIds) as $iso) {
                $holderByStart[$iso] ??= $professional;
            }
        }

        uksort($holderByStart, static fn (string $a, string $b): int => Carbon::parse($a) <=> Carbon::parse($b));

        return array_map(
            static fn (string $iso, User $professional): array => [
                'starts_at' => $iso,
                'professional' => [
                    'id' => $professional->id,
                    'name' => $professional->name,
                ],
            ],
            array_keys($holderByStart),
            array_values($holderByStart),
        );
    }

    /**
     * Equipamentos exigidos e salas compatíveis para montar a grade; nulo quando
     * algum equipamento do procedimento está inativo e a grade sai vazia.
     *
     * @return array{0: list<string>, 1: list<string>}|null
     */
    private function gridResources(string $clinicId, Procedure $procedure): ?array
    {
        $equipmentIds = $this->procedures->equipmentIds($procedure);

        if ($this->reservation->inactiveEquipment($clinicId, $equipmentIds) !== null) {
            return null;
        }

        return [$equipmentIds, $this->roomCompatibility->compatibleRooms($clinicId, $procedure)->modelKeys()];
    }

    /**
     * Resolve a clínica do ator, que dá o fuso em que o dia da agenda é lido —
     * a janela de cada dia vem da grade semanal, não mais da clínica.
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
     * @return list<string> horários de início em ISO 8601, em UTC
     */
    private function nextFreeSlots(AppointmentPlan $plan, string $professionalId, string $roomId, ?string $ignoreId = null): array
    {
        $day = $plan->startsAt->copy()->setTimezone($plan->clinic->timezone)->startOfDay();

        $slots = $this->freeSlotsForDay($plan->clinic, $professionalId, $plan->procedure, $plan->equipmentIds, $day, [$roomId], $ignoreId);

        $upcoming = array_values(array_filter(
            $slots,
            fn (string $iso): bool => Carbon::parse($iso)->gte($plan->startsAt),
        ));

        return array_slice($upcoming, 0, self::MAX_SUGGESTIONS);
    }

    /**
     * Varre o dia na granularidade da grade e devolve os horários em que o
     * profissional, o equipamento e ao menos uma das salas informadas estão
     * livres e fora de ausência e de manutenção, respeitando a janela daquele dia na grade semanal e a antecedência
     * mínima. Dia não atendido não tem slot algum: a varredura nem começa.
     *
     * @param  list<string>  $equipmentIds  equipamentos que o procedimento exige
     * @param  list<string>  $roomIds  salas candidatas — uma única quando a
     *                                 disponibilidade é restrita à sala escolhida
     * @param  string|null  $ignoreId  agendamento a desconsiderar — no
     *                                 reagendamento, o horário que ele ocupa
     *                                 hoje está livre para ele mesmo
     * @return list<string> horários de início em ISO 8601, em UTC
     */
    private function freeSlotsForDay(Clinic $clinic, string $professionalId, Procedure $procedure, array $equipmentIds, Carbon $day, array $roomIds, ?string $ignoreId = null): array
    {
        $window = $this->timeRules->businessWindowFor($clinic, $day);

        if ($window === null) {
            return [];
        }

        return $this->scanFreeSlots($window, $this->occupancyOn($clinic, $day, $ignoreId), $this->timeRules->minimumStart(), $professionalId, $procedure, $equipmentIds, $roomIds);
    }

    /**
     * Ocupação do dia na clínica inteira. Não depende do profissional nem da
     * sala, então quem varre vários profissionais no mesmo dia lê uma vez só.
     */
    private function occupancyOn(Clinic $clinic, Carbon $day, ?string $ignoreId = null): DayOccupancy
    {
        $from = $day->copy()->utc();
        $to = $day->copy()->endOfDay()->utc();

        return new DayOccupancy(
            appointments: $this->appointments->activeBetween($clinic->id, $from, $to)
                ->reject(fn (Appointment $a): bool => $a->id === $ignoreId),
            maintenance: $this->maintenance->overlappingBetween($clinic->id, $from, $to),
            absences: $this->absences->overlappingBetween($clinic->id, $from, $to),
        );
    }

    /**
     * Varredura em memória de um profissional sobre a janela e a ocupação já
     * carregadas.
     *
     * @param  array{0: Carbon, 1: Carbon}  $window
     * @param  list<string>  $equipmentIds
     * @param  list<string>  $roomIds
     * @return list<string> horários de início em ISO 8601, em UTC
     */
    private function scanFreeSlots(array $window, DayOccupancy $occupancy, Carbon $minStart, string $professionalId, Procedure $procedure, array $equipmentIds, array $roomIds): array
    {
        [$opening, $closing] = $window;

        $slots = [];
        $cursor = $opening->copy();
        $lastStart = $closing->copy()->subMinutes($procedure->duration_minutes);

        while ($cursor->lte($lastStart)) {
            $slotStart = $cursor->copy();
            $slotEnd = $slotStart->copy()->addMinutes($procedure->duration_minutes);

            if ($slotStart->gte($minStart)
                && $this->slotIsFree($occupancy, $roomIds, $professionalId, $equipmentIds, $slotStart, $slotEnd)
            ) {
                $slots[] = $slotStart->toISOString();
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
        return $this->changeStatus($actor, $id, function (Appointment $appointment) use ($reason): Appointment {
            if (! $appointment->isCancellable()) {
                throw ValidationException::withMessages([
                    'status' => ['Apenas agendamentos pendentes ou confirmados podem ser cancelados.'],
                ]);
            }

            return $this->appointments->update($appointment, [
                'status' => AppointmentStatus::Cancelled,
                'cancelled_at' => now(),
                'cancellation_reason' => $reason,
                'late_cancellation' => now()->diffInHours($appointment->starts_at, false) < self::LATE_CANCELLATION_HOURS,
                'review_reason' => null,
            ])->load('reminder');
        });
    }

    /**
     * Confirma o agendamento pendente, movendo-o para 'confirmed'.
     *
     * @throws ModelNotFoundException
     * @throws ValidationException
     */
    public function confirm(User $actor, string $id): Appointment
    {
        return $this->changeStatus(
            $actor,
            $id,
            fn (Appointment $appointment): Appointment => $this->applyConfirmation($appointment)
                ->load(['client', 'professional', 'procedure', 'room', 'reminder']),
        );
    }

    /**
     * Confirma o agendamento já travado pelo chamador, pela equipe ou pelo link da paciente.
     *
     * @throws ValidationException
     */
    public function applyConfirmation(Appointment $appointment): Appointment
    {
        if (! $appointment->isConfirmable()) {
            throw ValidationException::withMessages([
                'status' => ['Apenas agendamentos pendentes podem ser confirmados.'],
            ]);
        }

        return $this->appointments->update($appointment, [
            'status' => AppointmentStatus::Confirmed,
            'review_reason' => null,
        ]);
    }

    /**
     * @throws ModelNotFoundException
     * @throws ValidationException
     */
    public function markNoShow(User $actor, string $id): Appointment
    {
        return $this->changeStatus($actor, $id, function (Appointment $appointment): Appointment {
            if (! $appointment->isMissable()) {
                throw ValidationException::withMessages([
                    'status' => ['Apenas agendamentos pendentes ou confirmados podem ser marcados como falta.'],
                ]);
            }

            $this->assertStarted($appointment);

            return $this->appointments->update($appointment, [
                'status' => AppointmentStatus::NoShow,
                'review_reason' => null,
            ])->load(['client', 'professional', 'procedure', 'room', 'reminder']);
        });
    }

    /**
     * Inicia o atendimento, movendo o agendamento para 'in_progress' (habilita
     * o acesso ao prontuário). Sem acesso à agenda da clínica, só o profissional
     * do próprio agendamento inicia o atendimento.
     *
     * @throws ModelNotFoundException
     * @throws ValidationException
     */
    public function checkIn(User $actor, string $id): Appointment
    {
        return $this->changeStatus($actor, $id, function (Appointment $appointment) use ($actor): Appointment {
            $this->ensureVisibleTo($actor, $appointment);

            if (! $appointment->isCheckInable()) {
                throw ValidationException::withMessages([
                    'status' => ['Apenas agendamentos pendentes ou confirmados podem iniciar atendimento.'],
                ]);
            }

            return $this->appointments->update($appointment, [
                'status' => AppointmentStatus::InProgress,
                'review_reason' => null,
            ])->load(['client', 'professional', 'procedure', 'room', 'reminder']);
        });
    }

    /**
     * Valida e grava a mudança de status sobre a linha travada.
     *
     * @param  callable(Appointment): Appointment  $change
     *
     * @throws ModelNotFoundException
     * @throws ValidationException
     */
    private function changeStatus(User $actor, string $id, callable $change): Appointment
    {
        return DB::transaction(function () use ($actor, $id, $change): Appointment {
            $appointment = $this->appointments->findForClinic($actor->clinic_id, $id, lock: true)
                ?? throw new ModelNotFoundException;

            return $change($appointment);
        });
    }

    /**
     * O profissional a que a agenda do ator se restringe: o próprio ator, sem
     * acesso à agenda da clínica, ou nenhum, com ele.
     */
    private function agendaRestrictedTo(User $actor): ?string
    {
        return $actor->can(PermissionName::AppointmentsViewAll->value) ? null : $actor->id;
    }

    /**
     * O agendamento fora da agenda do ator responde como inexistente para não
     * revelar a agenda de outro profissional.
     *
     * @throws ModelNotFoundException
     */
    private function ensureVisibleTo(User $actor, Appointment $appointment): void
    {
        $professionalId = $this->agendaRestrictedTo($actor);

        if ($professionalId !== null && $appointment->professional_id !== $professionalId) {
            throw new ModelNotFoundException;
        }
    }

    /**
     * Recusa a falta antes da hora. Faltar é constatação, não previsão: enquanto
     * o atendimento não começou o cliente ainda pode chegar, e quem avisou que
     * não vem deve ser cancelado — fluxo que já existe e registra o motivo.
     *
     * O corte é o início, não o término: a ausência já é fato aos dez minutos
     * de atraso, e esperar a reserva inteira passar só atrasaria o registro.
     *
     * @throws ValidationException
     */
    private function assertStarted(Appointment $appointment): void
    {
        if (! $appointment->starts_at->isPast()) {
            throw ValidationException::withMessages([
                'status' => ['Só é possível marcar falta depois do horário de início do atendimento.'],
            ]);
        }
    }

    /**
     * Recusa a edição de agendamento que não está mais em estado editável,
     * dizendo qual é o motivo — o front precisa distinguir "cancelado" de
     * "em atendimento" para orientar quem está na recepção.
     *
     * Ter passado não bloqueia: corrigir o registro do que já aconteceu é
     * justamente o que a recepção precisa fazer com o agendamento que ficou
     * para trás. O estado é que decide, e o encerrado continua intocável.
     *
     * @throws ValidationException
     */
    private function assertEditable(Appointment $appointment): void
    {
        if (! $appointment->status->isOpen()) {
            throw ValidationException::withMessages(['status' => [match ($appointment->status) {
                AppointmentStatus::InProgress => 'Agendamento em atendimento não pode ser editado.',
                AppointmentStatus::Completed => 'Agendamento concluído não pode ser editado.',
                AppointmentStatus::Cancelled => 'Agendamento cancelado não pode ser editado.',
                AppointmentStatus::NoShow => 'Agendamento marcado como falta não pode ser editado.',
                AppointmentStatus::Pending, AppointmentStatus::Confirmed => throw new LogicException(
                    'Status em aberto não bloqueia a edição.'
                ),
            }]]);
        }
    }

    /**
     * Recusa profissional e sala que o procedimento não aceita. O agendamento
     * só admite a combinação que os lookups do formulário oferecem: o
     * profissional precisa estar habilitado ao procedimento e a sala precisa
     * abrigar cada equipamento fixo que ele exige.
     *
     * @throws ValidationException
     */
    private function assertResourcesCompatible(
        string $clinicId,
        Procedure $procedure,
        string $professionalId,
        string $roomId,
    ): void {
        if (! $this->procedures->hasProfessional($procedure, $professionalId)) {
            throw ValidationException::withMessages([
                'professional_id' => ['O profissional selecionado não realiza este procedimento.'],
            ]);
        }

        $outside = $this->roomCompatibility->equipmentOutsideRoom($clinicId, $procedure, $roomId);

        if ($outside !== null) {
            throw ValidationException::withMessages([
                'room_id' => ["A sala selecionada não é compatível com o equipamento {$outside->name}."],
            ]);
        }
    }

    /**
     * Um slot está livre quando o profissional não está ocupado nem ausente,
     * nenhum dos equipamentos exigidos está em uso nem em manutenção, e sobra
     * ao menos uma sala candidata sem agendamento e sem manutenção. Agendamento
     * sem sala, gravado antes de o portal reservar sala, ocupa uma das livres.
     *
     * @param  list<string>  $roomIds
     * @param  list<string>  $equipmentIds
     */
    private function slotIsFree(
        DayOccupancy $occupancy,
        array $roomIds,
        string $professionalId,
        array $equipmentIds,
        Carbon $slotStart,
        Carbon $slotEnd,
    ): bool {
        $overlapping = $occupancy->appointments->filter(
            fn (Appointment $a): bool => $a->overlaps($slotStart, $slotEnd)
        );

        $professionalBusy = $overlapping->contains(
            fn (Appointment $a): bool => $a->professional_id === $professionalId
        );

        $professionalAbsent = $occupancy->absences->contains(
            fn (ProfessionalAbsence $absence): bool => $absence->user_id === $professionalId
                && $absence->overlaps($slotStart, $slotEnd)
        );

        if ($professionalBusy || $professionalAbsent) {
            return false;
        }

        $maintained = $occupancy->maintenance->filter(
            fn (MaintenanceWindow $window): bool => $window->overlaps($slotStart, $slotEnd)
        );

        $equipmentBusy = $overlapping->contains(
            fn (Appointment $a): bool => $a->equipment->pluck('id')->intersect($equipmentIds)->isNotEmpty()
        );

        $equipmentMaintained = $maintained->contains(
            fn (MaintenanceWindow $window): bool => $window->maintainable_type === Equipment::class
                && in_array($window->maintainable_id, $equipmentIds, true)
        );

        if ($equipmentBusy || $equipmentMaintained) {
            return false;
        }

        $unavailableRoomIds = [
            ...$overlapping->pluck('room_id')->filter()->all(),
            ...$maintained->where('maintainable_type', Room::class)->pluck('maintainable_id')->all(),
        ];

        $withoutRoom = $overlapping->whereNull('room_id')->count();

        return count(array_diff($roomIds, $unavailableRoomIds)) > $withoutRoom;
    }
}
