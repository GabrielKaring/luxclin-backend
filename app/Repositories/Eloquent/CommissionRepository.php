<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\CommissionStatus;
use App\Models\Commission;
use App\Repositories\Contracts\CommissionRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

class CommissionRepository implements CommissionRepositoryInterface
{
    public function paginate(?string $professionalId = null, ?string $period = null): LengthAwarePaginator
    {
        return $this->withExtractShape($this->filtered($professionalId, $period))->paginate(20);
    }

    /**
     * @return Collection<int, Commission>
     */
    public function allForPeriod(?string $professionalId = null, ?string $period = null): Collection
    {
        return $this->withExtractShape($this->filtered($professionalId, $period))
            ->with([
                'professional:id,name,deleted_at',
                'procedure' => fn (BelongsTo $relation) => $relation->withTrashed()->select('id', 'name', 'deleted_at'),
            ])
            ->get();
    }

    /**
     * @return array{commissions_count: int, total_amount: float, open_count: int, last_paid_at: ?string}
     */
    public function aggregate(?string $professionalId = null, ?string $period = null): array
    {
        $row = $this->filtered($professionalId, $period)
            ->toBase()
            ->selectRaw(
                'COUNT(*) AS commissions_count,'
                .' COALESCE(SUM(amount), 0) AS total_amount,'
                .' COUNT(CASE WHEN status = ? THEN 1 END) AS open_count,'
                .' MAX(paid_at) AS last_paid_at',
                [CommissionStatus::Open->value],
            )
            ->first();

        return [
            'commissions_count' => (int) $row->commissions_count,
            'total_amount' => round((float) $row->total_amount, 2),
            'open_count' => (int) $row->open_count,
            'last_paid_at' => $row->last_paid_at,
        ];
    }

    public function findByAppointmentId(string $appointmentId): ?Commission
    {
        return Commission::withoutGlobalScopes()
            ->where('appointment_id', $appointmentId)
            ->first();
    }

    public function create(array $data): Commission
    {
        return Commission::create($data);
    }

    public function lockOpenForPeriod(string $clinicId, string $period): Collection
    {
        return Commission::withoutGlobalScopes()
            ->where('clinic_id', $clinicId)
            ->where('period', $period)
            ->where('status', CommissionStatus::Open)
            ->lockForUpdate()
            ->get();
    }

    public function closeCommissions(Collection $commissions): void
    {
        $paidAt = now();

        foreach ($commissions as $commission) {
            if ($commission->status !== CommissionStatus::Open) {
                continue;
            }

            $commission->update(['status' => CommissionStatus::Paid, 'paid_at' => $paidAt]);
        }
    }

    /**
     * Comissões do período abertas por situação
     *
     * @return array{total: float, paid: float, open: float}
     */
    public function sumAmountsForPeriod(string $clinicId, string $period, ?string $professionalId = null): array
    {
        $row = Commission::withoutGlobalScopes()
            ->where('clinic_id', $clinicId)
            ->where('period', $period)
            ->when($professionalId, fn (Builder $q) => $q->where('professional_id', $professionalId))
            ->toBase()
            ->selectRaw(
                'COALESCE(SUM(amount), 0) AS total_amount,'
                .' COALESCE(SUM(CASE WHEN status = ? THEN amount END), 0) AS paid_amount,'
                .' COALESCE(SUM(CASE WHEN status = ? THEN amount END), 0) AS open_amount',
                [CommissionStatus::Paid->value, CommissionStatus::Open->value],
            )
            ->first();

        return [
            'total' => round((float) $row->total_amount, 2),
            'paid' => round((float) $row->paid_amount, 2),
            'open' => round((float) $row->open_amount, 2),
        ];
    }

    public function sumAmountsByProfessionalForPeriod(string $clinicId, string $period): array
    {
        return Commission::withoutGlobalScopes()
            ->where('clinic_id', $clinicId)
            ->where('period', $period)
            ->toBase()
            ->selectRaw('professional_id, SUM(amount) AS total_amount')
            ->groupBy('professional_id')
            ->pluck('total_amount', 'professional_id')
            ->map(fn ($total): float => round((float) $total, 2))
            ->all();
    }

    public function sumAmountForProfessionalStartingBetween(string $clinicId, string $professionalId, CarbonInterface $from, CarbonInterface $until): float
    {
        $total = Commission::withoutGlobalScopes()
            ->join('appointments', 'appointments.id', '=', 'commissions.appointment_id')
            ->where('commissions.clinic_id', $clinicId)
            ->where('commissions.professional_id', $professionalId)
            ->where('appointments.starts_at', '>=', $from)
            ->where('appointments.starts_at', '<', $until)
            ->sum('commissions.amount');

        return round((float) $total, 2);
    }

    public function existsForPeriod(string $clinicId, string $period): bool
    {
        return Commission::withoutGlobalScopes()
            ->where('clinic_id', $clinicId)
            ->where('period', $period)
            ->exists();
    }

    public function existsForClinic(string $clinicId): bool
    {
        return Commission::withoutGlobalScopes()
            ->where('clinic_id', $clinicId)
            ->exists();
    }

    private function withExtractShape(Builder $query): Builder
    {
        return $query
            ->with(['professional:id,name', 'procedure:id,name', 'appointment:id,starts_at'])
            ->orderByDesc('created_at');
    }

    private function filtered(?string $professionalId, ?string $period): Builder
    {
        return Commission::query()
            ->when($professionalId, fn (Builder $q) => $q->where('professional_id', $professionalId))
            ->when($period, fn (Builder $q) => $q->where('period', $period));
    }
}
