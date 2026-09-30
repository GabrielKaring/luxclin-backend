<?php

declare(strict_types=1);

namespace App\Services\Appointment;

use App\Enums\AppointmentStatus;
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
use App\Repositories\Contracts\EquipmentRepositoryInterface;
use App\Repositories\Contracts\MaintenanceWindowRepositoryInterface;
use App\Repositories\Contracts\ProcedureRepositoryInterface;
use App\Repositories\Contracts\ProfessionalAbsenceRepositoryInterface;
use App\Repositories\Contracts\RoomRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Support\DayPeriod;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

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
        private readonly UserRepositoryInterface $users,
        private readonly EquipmentRepositoryInterface $equipment,
    ) {}

    /**
     * Cria um agendamento validando profissional + sala + equipamento.
     *
     * A verificação prévia rejeita o conflito já visível e devolve qual recurso
     * está ocupado. Contra concorrência, o profissional, a sala e o equipamento
     * são serializados pelas travas nas linhas deles, sempre nessa ordem e as
     * salas por id: a do profissional também é tomada por quem lança ausência,
     * e as de sala e equipamento por quem agenda manutenção. As constraints de
     * sobreposição do banco seguem como rede contra quem grava sem as travas.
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

        return $this->reserve($clinicId, $data, null, fn (AppointmentPlan $plan): Appointment => $this->appointments->create([
            'clinic_id' => $clinicId,
            'client_id' => $data['client_id'],
            'professional_id' => $data['professional_id'],
            'procedure_id' => $plan->procedure->id,
            'room_id' => $data['room_id'],
            'equipment_id' => $plan->procedure->equipment_id,
            'starts_at' => $plan->startsAt,
            'ends_at' => $plan->endsAt,
            'status' => AppointmentStatus::Pending,
            'price' => $plan->procedure->price,
            'notes' => $data['notes'] ?? null,
        ]));
    }

    /**
     * Reagenda/edita um agendamento revalidando os três recursos, agora
     * ignorando o próprio agendamento — sem isso ele conflitaria consigo mesmo,
     * já que o horário que ocupa hoje está livre para ele.
     *
     * A constraint EXCLUDE do banco não conflita com a própria linha num UPDATE,
     * então a exclusão precisa ser explícita apenas na verificação em PHP; a
     * rede do banco continua valendo contra terceiros.
     *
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
        return $this->reserve($actor->clinic_id, $data, $id, function (AppointmentPlan $plan, Appointment $appointment) use ($data): Appointment {
            $rescheduled = $appointment->starts_at->ne($plan->startsAt);

            return $this->appointments->update($appointment, [
                'professional_id' => $data['professional_id'],
                'procedure_id' => $plan->procedure->id,
                'room_id' => $data['room_id'],
                'equipment_id' => $plan->procedure->equipment_id,
                'starts_at' => $plan->startsAt,
                'ends_at' => $plan->endsAt,
                'price' => $plan->procedure->price,
                'notes' => $data['notes'] ?? null,
                'status' => $rescheduled ? AppointmentStatus::Pending : $appointment->status,
                'review_reason' => $rescheduled ? null : $appointment->review_reason,
            ]);
        });
    }

    /**
     * Valida o que marcar e reagendar exigem igualmente — procedimento e sala
     * ativos da clínica, antecedência mínima, janela de funcionamento e
     * compatibilidade dos recursos — e devolve o intervalo já em UTC.
     *
     * A ordem importa: é ela que define qual campo erra quando o payload tem
     * mais de um problema.
     *
     * @param array{
     *     professional_id: string,
     *     procedure_id: string,
     *     room_id: string,
     *     starts_at: string
     * } $data
     * @param  Appointment|null  $current  o agendamento editado, e o que distingue
     *                                     edição de criação — reenviar o horário
     *                                     intacto dispensa a antecedência mínima,
     *                                     senão corrigir uma observação na última
     *                                     hora seria recusado por causa do horário;
     *                                     manter o profissional dispensa a recusa
     *                                     de inativo, senão o agendamento de quem
     *                                     foi desativado não poderia ser remarcado;
     *                                     manter profissional e intervalo dispensa
     *                                     a recusa por ausência, senão o agendamento
     *                                     que já caía numa ausência lançada depois
     *                                     não poderia nem ter a observação corrigida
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

        // Na criação a antecedência vale sempre — inclusive para recusar horário
        // passado. Na edição ela só protege o horário futuro: reenviar o horário
        // intacto dispensa a regra, e apontar o registro para um horário que já
        // passou é o caso de uso de quem corrige o que de fato aconteceu.
        if ($current === null || ($startsAt->ne($current->starts_at) && $startsAt->isFuture())) {
            $this->timeRules->assertMinimumAdvance($startsAt);
        }

        // Término calculado a partir da duração do procedimento.
        $endsAt = $startsAt->copy()->addMinutes($procedure->duration_minutes);

        // A janela é conferida sempre: mesmo com o início intacto, um
        // procedimento mais longo pode estourar o fechamento da clínica.
        $this->timeRules->assertWithinBusinessHours($clinic, $startsAt, $endsAt);

        $assigning = $current === null || strcasecmp($current->professional_id, $data['professional_id']) !== 0;

        if ($assigning) {
            $this->assignment->assertActive($data['professional_id']);
        }

        $this->assertResourcesCompatible($clinicId, $procedure, $data['professional_id'], $data['room_id']);

        if ($assigning || $startsAt->ne($current->starts_at) || $endsAt->ne($current->ends_at)) {
            $this->assignment->assertNotAbsent($clinicId, $data['professional_id'], $startsAt, $endsAt);
        }

        return new AppointmentPlan($clinic, $procedure, $startsAt, $endsAt);
    }

    /**
     * @throws ValidationException
     */
    private function assertNotUnderMaintenance(
        string $clinicId,
        string $roomId,
        ?string $equipmentId,
        Carbon $startsAt,
        Carbon $endsAt,
    ): void {
        if ($this->maintenance->overlaps($clinicId, Room::class, $roomId, $startsAt, $endsAt)) {
            throw ValidationException::withMessages([
                'room_id' => ['Sala em manutenção no período escolhido.'],
            ]);
        }

        if ($equipmentId !== null && $this->maintenance->overlaps($clinicId, Equipment::class, $equipmentId, $startsAt, $endsAt)) {
            throw ValidationException::withMessages([
                'procedure_id' => ['O equipamento deste procedimento está em manutenção no período escolhido.'],
            ]);
        }
    }

    /**
     * Persiste o agendamento com profissional, salas e equipamento travados e
     * os três recursos verificados, traduzindo qualquer conflito para a
     * resposta que o front espera. Na edição, a sala de onde o agendamento sai
     * também é travada, para a manutenção dela não marcar o que já foi movido,
     * e o agendamento é gravado a partir da linha travada, para não passar por
     * cima de um cancelamento concorrente.
     *
     * @param array{
     *     professional_id: string,
     *     procedure_id: string,
     *     room_id: string,
     *     starts_at: string
     * } $data
     * @param  string|null  $editingId  agendamento editado, a desconsiderar na
     *                                  verificação — no reagendamento ele não
     *                                  conflita consigo mesmo, e a constraint
     *                                  EXCLUDE do banco também não o faz num
     *                                  UPDATE
     * @param  callable(AppointmentPlan, Appointment|null): Appointment  $persist
     *
     * @throws ModelNotFoundException
     * @throws ValidationException
     * @throws ResourceConflictException
     */
    private function reserve(string $clinicId, array $data, ?string $editingId, callable $persist): Appointment
    {
        $plan = null;

        try {
            return DB::transaction(function () use ($clinicId, $data, $editingId, $persist, &$plan): Appointment {
                $current = $editingId === null ? null : $this->editable($clinicId, $editingId);

                [$plan, $current] = $this->lockResources($clinicId, $data, $current);

                $this->assertNotUnderMaintenance($clinicId, $data['room_id'], $plan->procedure->equipment_id, $plan->startsAt, $plan->endsAt);

                $this->assertResourcesAvailable(
                    clinicId: $plan->clinic->id,
                    professionalId: $data['professional_id'],
                    roomId: $data['room_id'],
                    equipmentId: $plan->procedure->equipment_id,
                    startsAt: $plan->startsAt,
                    endsAt: $plan->endsAt,
                    ignoreId: $editingId,
                );

                try {
                    return $persist($plan, $current);
                } catch (QueryException $e) {
                    throw ResourceConflictException::fromOverlapViolation($e) ?? $e;
                }
            });
        } catch (ResourceConflictException $e) {
            // Tanto a verificação prévia quanto a violação de constraint chegam
            // aqui; anexa as alternativas num único ponto, fora da transação já
            // revertida.
            throw $e->withSuggestions(
                $this->nextFreeSlots($plan->clinic, $data['professional_id'], $plan->procedure, $data['room_id'], $plan->startsAt, $editingId)
            );
        }
    }

    /**
     * Trava profissional, salas e equipamento, nessa ordem, e por último o
     * agendamento editado. A sala de origem e as dispensas do plano saem da
     * leitura anterior à trava; se outra gravação mudou sala, profissional ou
     * horário nesse meio tempo, as travas voltam ao savepoint e tudo é refeito
     * com a linha relida, em vez de travar a sala certa fora da ordem por id.
     *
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
                $this->users->lockForUpdate($data['professional_id']);

                $this->rooms->lockForUpdate(array_values(array_filter([$data['room_id'], $beforeLock?->room_id])));

                $plan = $this->plan($clinicId, $data, $beforeLock);

                if ($plan->procedure->equipment_id !== null) {
                    $this->equipment->lockForUpdate($plan->procedure->equipment_id);
                }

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
     * Lista os agendamentos da agenda em um intervalo (dia ou semana),
     * opcionalmente filtrados por profissional, com relações carregadas.
     *
     * @return Collection<int, Appointment>
     */
    public function list(User $actor, string $from, ?string $to = null, ?string $professionalId = null): Collection
    {
        $clinic = $this->clinic($actor->clinic_id);

        $start = DayPeriod::on($from, $clinic->timezone)->start;
        $end = DayPeriod::on($to ?? $from, $clinic->timezone)->end();

        return $this->appointments->listForRange($clinic->id, $start, $end, $professionalId);
    }

    /**
     * Slots livres do dia considerando os três recursos (profissional,
     * equipamento do procedimento e ao menos uma sala ativa disponível), fora
     * de ausência do profissional e de manutenção da sala e do equipamento.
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

        if (! $this->assignment->isActive($professionalId)) {
            return [];
        }

        $clinic = $this->clinic($clinicId);

        // O dia consultado é interpretado no fuso da clínica (a janela é local).
        $day = Carbon::parse($date, $clinic->timezone)->startOfDay();

        // Disponibilidade da grade: livre se qualquer sala ativa comporta o slot.
        return $this->freeSlotsForDay($clinic, $professionalId, $procedure, $day, $this->rooms->activeIds($clinicId));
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

        $roomIds = $this->rooms->activeIds($clinicId);
        $occupancy = $this->occupancyOn($clinic, $day);
        $minStart = $this->timeRules->minimumStart();

        /** @var array<string, User> $holderByStart */
        $holderByStart = [];

        foreach ($this->procedures->activeProfessionals($procedure) as $professional) {
            foreach ($this->scanFreeSlots($window, $occupancy, $minStart, $professional->id, $procedure, $roomIds) as $iso) {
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
     * @return list<string> horários de início em ISO 8601
     */
    private function nextFreeSlots(Clinic $clinic, string $professionalId, Procedure $procedure, string $roomId, Carbon $startsAt, ?string $ignoreId = null): array
    {
        $day = $startsAt->copy()->setTimezone($clinic->timezone)->startOfDay();

        $slots = $this->freeSlotsForDay($clinic, $professionalId, $procedure, $day, [$roomId], $ignoreId);

        $upcoming = array_values(array_filter(
            $slots,
            fn (string $iso): bool => Carbon::parse($iso)->gte($startsAt),
        ));

        return array_slice($upcoming, 0, self::MAX_SUGGESTIONS);
    }

    /**
     * Varre o dia na granularidade da grade e devolve os horários em que o
     * profissional, o equipamento e ao menos uma das salas informadas estão
     * livres e fora de ausência e de manutenção, respeitando a janela daquele dia na grade semanal e a antecedência
     * mínima. Dia não atendido não tem slot algum: a varredura nem começa.
     *
     * @param  list<string>  $roomIds  salas candidatas — uma única quando a
     *                                 disponibilidade é restrita à sala escolhida
     * @param  string|null  $ignoreId  agendamento a desconsiderar — no
     *                                 reagendamento, o horário que ele ocupa
     *                                 hoje está livre para ele mesmo
     * @return list<string> horários de início em ISO 8601
     */
    private function freeSlotsForDay(Clinic $clinic, string $professionalId, Procedure $procedure, Carbon $day, array $roomIds, ?string $ignoreId = null): array
    {
        $window = $this->timeRules->businessWindowFor($clinic, $day);

        if ($window === null) {
            return [];
        }

        return $this->scanFreeSlots($window, $this->occupancyOn($clinic, $day, $ignoreId), $this->timeRules->minimumStart(), $professionalId, $procedure, $roomIds);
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
     * @param  list<string>  $roomIds
     * @return list<string> horários de início em ISO 8601
     */
    private function scanFreeSlots(array $window, DayOccupancy $occupancy, Carbon $minStart, string $professionalId, Procedure $procedure, array $roomIds): array
    {
        [$opening, $closing] = $window;

        $slots = [];
        $cursor = $opening->copy();
        $lastStart = $closing->copy()->subMinutes($procedure->duration_minutes);

        while ($cursor->lte($lastStart)) {
            $slotStart = $cursor->copy();
            $slotEnd = $slotStart->copy()->addMinutes($procedure->duration_minutes);

            if ($slotStart->gte($minStart)
                && $this->slotIsFree($occupancy, $roomIds, $professionalId, $procedure->equipment_id, $slotStart, $slotEnd)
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
            ]);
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
        return $this->changeStatus($actor, $id, function (Appointment $appointment): Appointment {
            if (! $appointment->isConfirmable()) {
                throw ValidationException::withMessages([
                    'status' => ['Apenas agendamentos pendentes podem ser confirmados.'],
                ]);
            }

            return $this->appointments->update($appointment, [
                'status' => AppointmentStatus::Confirmed,
                'review_reason' => null,
            ])->load(['client', 'professional', 'procedure', 'room']);
        });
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
            ])->load(['client', 'professional', 'procedure', 'room']);
        });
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
        return $this->changeStatus($actor, $id, function (Appointment $appointment): Appointment {
            if (! $appointment->isCheckInable()) {
                throw ValidationException::withMessages([
                    'status' => ['Apenas agendamentos pendentes ou confirmados podem iniciar atendimento.'],
                ]);
            }

            return $this->appointments->update($appointment, [
                'status' => AppointmentStatus::InProgress,
                'review_reason' => null,
            ])->load(['client', 'professional', 'procedure', 'room']);
        });
    }

    /**
     * Valida e grava a mudança de status sobre a linha travada, para que a
     * edição e outra mudança de status concorrentes esperem esta terminar e
     * decidam sobre o estado já gravado.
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
        if (! $this->procedures->hasProfessional($procedure, $professionalId)) {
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
        ?string $ignoreId = null,
    ): void {
        if ($this->appointments->hasOverlap($clinicId, 'professional_id', $professionalId, $startsAt, $endsAt, lock: true, ignoreId: $ignoreId)) {
            throw new ResourceConflictException('O profissional já possui um agendamento nesse horário.', 'professional');
        }

        if ($this->appointments->hasOverlap($clinicId, 'room_id', $roomId, $startsAt, $endsAt, lock: true, ignoreId: $ignoreId)) {
            throw new ResourceConflictException('A sala já está ocupada nesse horário.', 'room');
        }

        if ($equipmentId !== null
            && $this->appointments->hasOverlap($clinicId, 'equipment_id', $equipmentId, $startsAt, $endsAt, lock: true, ignoreId: $ignoreId)
        ) {
            throw new ResourceConflictException('O equipamento necessário está em uso nesse horário.', 'equipment');
        }
    }

    /**
     * Um slot está livre quando o profissional não está ocupado nem ausente, o
     * equipamento (se houver) não está em uso nem em manutenção, e sobra ao
     * menos uma sala candidata sem agendamento e sem manutenção.
     *
     * @param  list<string>  $roomIds
     */
    private function slotIsFree(
        DayOccupancy $occupancy,
        array $roomIds,
        string $professionalId,
        ?string $equipmentId,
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

        if ($equipmentId !== null && (
            $overlapping->contains(fn (Appointment $a): bool => $a->equipment_id === $equipmentId)
            || $maintained->contains(fn (MaintenanceWindow $window): bool => $window->maintainable_type === Equipment::class
                && $window->maintainable_id === $equipmentId)
        )) {
            return false;
        }

        $unavailableRoomIds = [
            ...$overlapping->pluck('room_id')->filter()->all(),
            ...$maintained->where('maintainable_type', Room::class)->pluck('maintainable_id')->all(),
        ];

        return count(array_diff($roomIds, $unavailableRoomIds)) > 0;
    }
}
