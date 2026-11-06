<?php

declare(strict_types=1);

namespace App\Services\Appointment;

use App\DTOs\Portal\ClientAppointmentFilters;
use App\Enums\AppointmentStatus;
use App\Enums\ResourceConflictKind;
use App\Exceptions\ProfessionalUnavailableException;
use App\Exceptions\ResourceConflictException;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\User;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\ProcedureRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AppointmentService
{
    public function __construct(
        private readonly AppointmentRepositoryInterface $appointments,
        private readonly ProcedureRepositoryInterface $procedures,
        private readonly ClinicRepositoryInterface $clinics,
        private readonly AppointmentTimeRules $timeRules,
        private readonly OnlineBookingRules $onlineBooking,
        private readonly ProfessionalAssignmentRules $assignment,
        private readonly ProcedureRoomCompatibility $roomCompatibility,
        private readonly AppointmentResourceReservation $reservation,
    ) {}

    /**
     * Lista agendamentos do cliente com paginação.
     *
     * @return LengthAwarePaginator<Appointment>
     */
    public function listForClient(string $clientId, ClientAppointmentFilters $filters): LengthAwarePaginator
    {
        return $this->appointments->listForClient($clientId, $filters);
    }

    /**
     * Cancela o agendamento do cliente decidindo sobre a linha travada, para que
     * status e horário gravados por outra transação entrem na validação.
     *
     * @throws ModelNotFoundException
     * @throws ValidationException
     */
    public function cancelForClient(string $clientId, string $appointmentId): Appointment
    {
        return DB::transaction(function () use ($clientId, $appointmentId): Appointment {
            $appointment = $this->appointments->findForClientForUpdate($clientId, $appointmentId)
                ?? throw new ModelNotFoundException;

            return $this->cancel($appointment, fromPortal: true);
        });
    }

    /**
     * Cria o agendamento do cliente reservando profissional, a primeira sala
     * compatível livre e os equipamentos do procedimento, pelo mesmo caminho da
     * recepção. Recurso que não atende vira 422 em `starts_at`: o cliente não
     * escolhe sala nem equipamento, só o horário.
     *
     * @param array{
     *     client_id: string,
     *     professional_id: string,
     *     procedure_id: string,
     *     starts_at: string,
     *     notes?: string
     * } $data
     *
     * @throws ValidationException
     */
    public function create(string $clinicId, array $data): Appointment
    {
        return DB::transaction(function () use ($clinicId, $data): Appointment {
            $procedure = $this->onlineBooking->resolveProcedure($clinicId, $data['procedure_id']);

            $roomIds = $this->roomCompatibility->compatibleRooms($clinicId, $procedure)->modelKeys();

            $refusal = null;

            foreach ($this->candidateProfessionals($procedure, $data['professional_id']) as $professionalId) {
                try {
                    return DB::transaction(fn (): Appointment => $this->reserveWith(
                        $clinicId,
                        $procedure,
                        $roomIds,
                        $professionalId,
                        preferred: $professionalId === $data['professional_id'],
                        data: $data,
                    ));
                } catch (ProfessionalUnavailableException $e) {
                    $refusal ??= $e->refusal;
                }
            }

            throw $refusal;
        });
    }

    /**
     * O enviado primeiro, depois os demais ativos habilitados na ordem da grade.
     *
     * @return list<string>
     */
    private function candidateProfessionals(Procedure $procedure, string $preferredId): array
    {
        $others = $this->procedures->activeProfessionals($procedure)
            ->reject(fn (User $professional): bool => strcasecmp($professional->id, $preferredId) === 0)
            ->modelKeys();

        return [$preferredId, ...$others];
    }

    /**
     * Valida e reserva com um profissional
     */
    private function reserveWith(
        string $clinicId,
        Procedure $procedure,
        array $roomIds,
        string $professionalId,
        bool $preferred,
        array $data,
    ): Appointment {
        $this->reservation->lockProfessionalAndRooms($professionalId, $roomIds);

        if ($preferred) {
            $this->assertAssignable($clinicId, $procedure, $professionalId);
        } elseif (! $this->assignment->isActive($clinicId, $professionalId)) {
            throw new ProfessionalUnavailableException(ValidationException::withMessages([
                'professional_id' => ['O profissional está inativo.'],
            ]));
        }

        $clinic = $this->clinic($clinicId);

        $startsAt = $this->timeRules->parse($clinic, $data['starts_at']);

        $this->timeRules->assertMinimumAdvance($startsAt);

        $endsAt = $startsAt->copy()->addMinutes($procedure->duration_minutes);

        $this->timeRules->assertWithinBusinessHours($clinic, $startsAt, $endsAt);

        try {
            $this->assignment->assertNotAbsent($clinicId, $professionalId, $startsAt, $endsAt);
        } catch (ValidationException $e) {
            throw new ProfessionalUnavailableException(self::onStartsAt($e));
        }

        if ($roomIds === []) {
            throw ValidationException::withMessages([
                'starts_at' => ['Não há sala compatível com este procedimento.'],
            ]);
        }

        $equipmentIds = $this->procedures->equipmentIds($procedure);

        $this->reservation->lockEquipment($equipmentIds);

        $plan = new AppointmentPlan($clinic, $procedure, $equipmentIds, $startsAt, $endsAt);

        try {
            return $this->reservation->reserve(
                professionalId: $professionalId,
                roomIds: $roomIds,
                plan: $plan,
                ignoreId: null,
                persist: fn (string $roomId): Appointment => $this->appointments->create([
                    'clinic_id' => $clinicId,
                    'client_id' => $data['client_id'],
                    'professional_id' => $professionalId,
                    'procedure_id' => $procedure->id,
                    'room_id' => $roomId,
                    'starts_at' => $startsAt,
                    'ends_at' => $endsAt,
                    'status' => AppointmentStatus::Pending,
                    'price' => $procedure->price,
                    'notes' => $data['notes'] ?? null,
                ], $equipmentIds),
            );
        } catch (ResourceConflictException $e) {
            $refusal = ValidationException::withMessages(['starts_at' => [$e->getMessage()]]);

            throw $e->conflict === ResourceConflictKind::Professional
                ? new ProfessionalUnavailableException($refusal)
                : $refusal;
        } catch (ValidationException $e) {
            throw self::onStartsAt($e);
        }
    }

    private static function onStartsAt(ValidationException $e): ValidationException
    {
        return ValidationException::withMessages(['starts_at' => Arr::flatten($e->errors())]);
    }

    /**
     * @throws ValidationException
     */
    private function assertAssignable(string $clinicId, Procedure $procedure, string $professionalId): void
    {
        $this->assignment->assertActive($clinicId, $professionalId);

        if (! $this->procedures->hasProfessional($procedure, $professionalId)) {
            throw ValidationException::withMessages([
                'professional_id' => ['O profissional selecionado não realiza este procedimento.'],
            ]);
        }
    }

    /**
     * Cancela um agendamento, respeitando a regra de 24h de antecedência para portal.
     *
     * @throws ValidationException
     */
    public function cancel(Appointment $appointment, bool $fromPortal = false): Appointment
    {
        if (! $appointment->isCancellable()) {
            throw ValidationException::withMessages([
                'status' => ['Apenas agendamentos pendentes ou confirmados podem ser cancelados.'],
            ]);
        }

        if ($fromPortal && now()->diffInHours($appointment->starts_at) < 24) {
            throw ValidationException::withMessages([
                'starts_at' => ['Cancelamentos com menos de 24h de antecedência devem ser feitos por telefone.'],
            ]);
        }

        return $this->appointments->update($appointment, [
            'status' => AppointmentStatus::Cancelled,
            'cancelled_at' => now(),
            'review_reason' => null,
        ]);
    }

    /**
     * Resolve a clínica, que dá o fuso em que o horário pedido é interpretado —
     * a janela de cada dia vem da grade semanal, não mais da clínica.
     *
     * @throws ModelNotFoundException
     */
    private function clinic(string $clinicId): Clinic
    {
        return $this->clinics->find($clinicId) ?? throw new ModelNotFoundException;
    }
}
