<?php

declare(strict_types=1);

namespace App\Services\Appointment;

use App\Models\Appointment;
use App\Models\Procedure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class AppointmentService
{
    /**
     * Lista agendamentos do cliente com paginação.
     *
     * @return LengthAwarePaginator<Appointment>
     */
    public function listForClient(string $clientId): LengthAwarePaginator
    {
        return Appointment::with(['procedure:id,name,duration_minutes', 'professional:id,name'])
            ->where('client_id', $clientId)
            ->orderByDesc('starts_at')
            ->paginate(15);
    }

    /**
     * Busca e cancela um agendamento do cliente, garantindo ownership.
     *
     * @throws ModelNotFoundException
     * @throws ValidationException
     */
    public function cancelForClient(string $clientId, string $appointmentId): Appointment
    {
        $appointment = Appointment::where('client_id', $clientId)->findOrFail($appointmentId);

        return $this->cancel($appointment, fromPortal: true);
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
     */
    public function create(string $clinicId, array $data): Appointment
    {
        $procedure = Procedure::withoutGlobalScopes()
            ->where('id', $data['procedure_id'])
            ->where('clinic_id', $clinicId)
            ->firstOrFail();

        $startsAt = Carbon::parse($data['starts_at']);
        $endsAt = $startsAt->copy()->addMinutes($procedure->duration_minutes);

        $this->assertNoConflict($data['professional_id'], $startsAt, $endsAt);

        return Appointment::create([
            'clinic_id' => $clinicId,
            'client_id' => $data['client_id'],
            'professional_id' => $data['professional_id'],
            'procedure_id' => $procedure->id,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'status' => Appointment::STATUS_PENDING,
            'price' => $procedure->price,
            'notes' => $data['notes'] ?? null,
        ]);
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

        $appointment->update([
            'status' => Appointment::STATUS_CANCELLED,
            'cancelled_at' => now(),
        ]);

        return $appointment->fresh();
    }

    /**
     * Valida que não há conflito de horário para o profissional.
     *
     * @throws ValidationException
     */
    private function assertNoConflict(string $professionalId, Carbon $startsAt, Carbon $endsAt): void
    {
        $conflict = Appointment::withoutGlobalScopes()
            ->where('professional_id', $professionalId)
            ->whereNotIn('status', [Appointment::STATUS_CANCELLED, Appointment::STATUS_NO_SHOW])
            ->where(function ($q) use ($startsAt, $endsAt): void {
                $q->whereBetween('starts_at', [$startsAt, $endsAt->copy()->subSecond()])
                    ->orWhereBetween('ends_at', [$startsAt->copy()->addSecond(), $endsAt])
                    ->orWhere(function ($q2) use ($startsAt, $endsAt): void {
                        $q2->where('starts_at', '<=', $startsAt)
                            ->where('ends_at', '>=', $endsAt);
                    });
            })
            ->exists();

        if ($conflict) {
            throw ValidationException::withMessages([
                'starts_at' => ['O profissional já possui um agendamento nesse horário.'],
            ]);
        }
    }
}
