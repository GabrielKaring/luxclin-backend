<?php

declare(strict_types=1);

namespace App\Services\Appointment;

use App\DTOs\Portal\ClientAppointmentFilters;
use App\Enums\AppointmentStatus;
use App\Exceptions\ResourceConflictException;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\ProcedureRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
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
        private readonly UserRepositoryInterface $users,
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
            $appointment = $this->appointments->findForClient($clientId, $appointmentId, lock: true)
                ?? throw new ModelNotFoundException;

            return $this->cancel($appointment, fromPortal: true);
        });
    }

    /**
     * Cria um agendamento, validando conflitos de horário do profissional.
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
            $this->users->lockForUpdate($data['professional_id']);

            $procedure = $this->onlineBooking->resolveProcedure($clinicId, $data['procedure_id']);

            $this->assignment->assertActive($data['professional_id']);

            if (! $this->procedures->hasProfessional($procedure, $data['professional_id'])) {
                throw ValidationException::withMessages([
                    'professional_id' => ['O profissional selecionado não realiza este procedimento.'],
                ]);
            }

            $clinic = $this->clinic($clinicId);

            $startsAt = $this->timeRules->parse($clinic, $data['starts_at']);

            $this->timeRules->assertMinimumAdvance($startsAt);

            $endsAt = $startsAt->copy()->addMinutes($procedure->duration_minutes);

            // O cliente marca a qualquer hora, sem depender da recepção — o que não
            // pode é o atendimento cair fora do funcionamento da clínica.
            $this->timeRules->assertWithinBusinessHours($clinic, $startsAt, $endsAt);

            $this->assignment->assertNotAbsent($clinicId, $data['professional_id'], $startsAt, $endsAt);

            $this->assertProfessionalAvailable($clinicId, $data['professional_id'], $startsAt, $endsAt);

            try {
                return $this->appointments->create([
                    'clinic_id' => $clinicId,
                    'client_id' => $data['client_id'],
                    'professional_id' => $data['professional_id'],
                    'procedure_id' => $procedure->id,
                    'starts_at' => $startsAt,
                    'ends_at' => $endsAt,
                    'status' => AppointmentStatus::Pending,
                    'price' => $procedure->price,
                    'notes' => $data['notes'] ?? null,
                ]);
            } catch (QueryException $e) {
                $conflict = ResourceConflictException::fromOverlapViolation($e);

                throw $conflict === null ? $e : ValidationException::withMessages([
                    'starts_at' => [$conflict->getMessage()],
                ]);
            }
        });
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

    /**
     * Valida que não há conflito de horário para o profissional na clínica.
     *
     * @throws ValidationException
     */
    private function assertProfessionalAvailable(string $clinicId, string $professionalId, Carbon $startsAt, Carbon $endsAt): void
    {
        if ($this->appointments->hasOverlap($clinicId, 'professional_id', $professionalId, $startsAt, $endsAt)) {
            throw ValidationException::withMessages([
                'starts_at' => ['O profissional já possui um agendamento nesse horário.'],
            ]);
        }
    }
}
