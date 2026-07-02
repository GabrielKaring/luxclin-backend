<?php

declare(strict_types=1);

namespace App\Services\Financial;

use App\Exceptions\ResourceConflictException;
use App\Models\Appointment;
use App\Models\Commission;
use App\Repositories\Contracts\CommissionRepositoryInterface;
use DomainException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class CommissionService
{
    public function __construct(
        private readonly CommissionRepositoryInterface $commissions,
    ) {}

    public function list(?string $professionalId = null, ?string $period = null): LengthAwarePaginator
    {
        return $this->commissions->paginate($professionalId, $period);
    }

    public function generateForAppointment(Appointment $appointment): Commission
    {
        if (! $appointment->isCompleted()) {
            throw new DomainException('Comissões só são geradas para agendamentos com status completed.');
        }

        $existing = $this->commissions->findByAppointmentId($appointment->id);

        if ($existing) {
            return $existing;
        }

        $procedure = $appointment->procedure;
        $amount = $this->calculate(
            type: $procedure->commission_type,
            commissionValue: (float) $procedure->commission_value,
            price: (float) $appointment->price,
        );

        return $this->commissions->create([
            'clinic_id' => $appointment->clinic_id,
            'appointment_id' => $appointment->id,
            'professional_id' => $appointment->professional_id,
            'procedure_id' => $appointment->procedure_id,
            'commission_type' => $procedure->commission_type,
            'commission_value' => $procedure->commission_value,
            'price' => $appointment->price,
            'amount' => $amount,
            'period' => Carbon::parse($appointment->starts_at)->format('Y-m'),
            'status' => 'open',
        ]);
    }

    public function calculate(string $type, float $commissionValue, float $price): float
    {
        if ($type === 'percentage') {
            return round($price * ($commissionValue / 100), 2);
        }

        return round($commissionValue, 2);
    }

    public function closePeriod(string $clinicId, string $period): array
    {
        if ($this->commissions->isPeriodClosed($clinicId, $period)) {
            throw new ResourceConflictException('Period already closed');
        }

        $openCommissions = $this->commissions->getOpenForPeriod($clinicId, $period);

        if ($openCommissions->isEmpty()) {
            throw ValidationException::withMessages(['period' => 'No completed appointments in this period']);
        }

        $this->commissions->closeCommissions($openCommissions);

        return [
            'total_commissions' => $openCommissions->count(),
            'total_amount' => round((float) $openCommissions->sum('amount'), 2),
            'professionals_count' => $openCommissions->pluck('professional_id')->unique()->count(),
        ];
    }

    public function getSummary(string $clinicId, string $period): array
    {
        $commissions = $this->commissions->getDataForSummary($clinicId, $period);

        $grossRevenue = round((float) $commissions->sum('price'), 2);
        $totalCommissions = round((float) $commissions->sum('amount'), 2);

        return [
            'period' => $period,
            'gross_revenue' => $grossRevenue,
            'total_commissions' => $totalCommissions,
            'net_profit' => round($grossRevenue - $totalCommissions, 2),
        ];
    }
}
