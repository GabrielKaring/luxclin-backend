<?php

declare(strict_types=1);

namespace App\Services\Financial;

use App\Models\Appointment;
use App\Models\Commission;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class CommissionService
{
    /**
     * Lista comissões da clínica com filtros opcionais por profissional e período.
     *
     * @return LengthAwarePaginator<Commission>
     */
    public function list(?string $professionalId = null, ?string $period = null): LengthAwarePaginator
    {
        return Commission::with(['professional:id,name', 'procedure:id,name', 'appointment:id,starts_at'])
            ->when($professionalId, fn ($q) => $q->where('professional_id', $professionalId))
            ->when($period, fn ($q) => $q->where('period', $period))
            ->orderByDesc('created_at')
            ->paginate(20);
    }

    /**
     * Gera uma comissão para um agendamento concluído.
     * Idempotente: não duplica se já existe comissão para o appointment.
     */
    public function generateForAppointment(Appointment $appointment): Commission
    {
        if (! $appointment->isCompleted()) {
            throw new \DomainException('Comissões só são geradas para agendamentos com status completed.');
        }

        /** @var Commission|null $existing */
        $existing = Commission::withoutGlobalScopes()->where('appointment_id', $appointment->id)->first();

        if ($existing) {
            return $existing;
        }

        $procedure = $appointment->procedure;
        $amount = $this->calculate(
            type: $procedure->commission_type,
            commissionValue: (float) $procedure->commission_value,
            price: (float) $appointment->price,
        );

        return Commission::create([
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

    /**
     * Calcula o valor da comissão conforme o tipo configurado no procedimento.
     */
    public function calculate(string $type, float $commissionValue, float $price): float
    {
        if ($type === 'percentage') {
            return round($price * ($commissionValue / 100), 2);
        }

        return round($commissionValue, 2);
    }

    /**
     * Fecha as comissões de um período, marcando-as como pagas.
     *
     * @return array{total_commissions: int, total_amount: float, professionals_count: int}
     *
     * @throws \DomainException quando o período já está fechado
     * @throws \DomainException quando não há atendimentos completed no período
     */
    public function closePeriod(string $clinicId, string $period): array
    {
        $alreadyClosed = Commission::withoutGlobalScopes()
            ->where('clinic_id', $clinicId)
            ->where('period', $period)
            ->where('status', 'paid')
            ->exists();

        if ($alreadyClosed) {
            throw new \DomainException('Period already closed');
        }

        $openCommissions = Commission::withoutGlobalScopes()
            ->where('clinic_id', $clinicId)
            ->where('period', $period)
            ->where('status', 'open')
            ->get();

        if ($openCommissions->isEmpty()) {
            throw new \UnderflowException('No completed appointments in this period');
        }

        DB::transaction(function () use ($openCommissions): void {
            $paidAt = now();

            Commission::withoutGlobalScopes()
                ->whereIn('id', $openCommissions->pluck('id'))
                ->update(['status' => 'paid', 'paid_at' => $paidAt]);
        });

        return [
            'total_commissions' => $openCommissions->count(),
            'total_amount' => round((float) $openCommissions->sum('amount'), 2),
            'professionals_count' => $openCommissions->pluck('professional_id')->unique()->count(),
        ];
    }

    /**
     * Retorna o resumo financeiro de um período para a clínica.
     *
     * @return array{gross_revenue: float, total_commissions: float, net_profit: float, period: string}
     */
    public function getSummary(string $clinicId, string $period): array
    {
        $commissions = Commission::withoutGlobalScopes()
            ->where('clinic_id', $clinicId)
            ->where('period', $period)
            ->get();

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
