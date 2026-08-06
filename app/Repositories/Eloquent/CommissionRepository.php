<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\CommissionStatus;
use App\Models\Commission;
use App\Repositories\Contracts\CommissionRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Alguns métodos usam withoutGlobalScopes() porque rodam em contextos sem
 * usuário autenticado no guard `api` (ex.: geração/fechamento de comissões
 * disparados por eventos). Nesses casos o isolamento de tenant é garantido
 * MANUALMENTE via where('clinic_id', ...) — todo método novo aqui deve
 * repetir esse filtro para não vazar dados entre clínicas.
 */
class CommissionRepository implements CommissionRepositoryInterface
{
    public function paginate(?string $professionalId = null, ?string $period = null): LengthAwarePaginator
    {
        return $this->filtered($professionalId, $period)
            ->with(['professional:id,name', 'procedure:id,name', 'appointment:id,starts_at'])
            ->orderByDesc('created_at')
            ->paginate(20);
    }

    /**
     * Agregados do conjunto filtrado inteiro, não da página — é o que sustenta
     * os totais do extrato quando o resultado passa de 20 linhas. Roda sobre a
     * mesma query da paginação, então o HasTenantScope continua valendo.
     *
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

    public function isPeriodClosed(string $clinicId, string $period): bool
    {
        return Commission::withoutGlobalScopes()
            ->where('clinic_id', $clinicId)
            ->where('period', $period)
            ->where('status', CommissionStatus::Paid)
            ->exists();
    }

    public function getOpenForPeriod(string $clinicId, string $period): Collection
    {
        return Commission::withoutGlobalScopes()
            ->where('clinic_id', $clinicId)
            ->where('period', $period)
            ->where('status', CommissionStatus::Open)
            ->get();
    }

    public function closeCommissions(Collection $commissions): void
    {
        DB::transaction(function () use ($commissions): void {
            Commission::withoutGlobalScopes()
                ->whereIn('id', $commissions->pluck('id'))
                ->update(['status' => CommissionStatus::Paid, 'paid_at' => now()]);
        });
    }

    public function getDataForSummary(string $clinicId, string $period): Collection
    {
        return Commission::withoutGlobalScopes()
            ->where('clinic_id', $clinicId)
            ->where('period', $period)
            ->get();
    }

    /**
     * Query base do extrato: os filtros da listagem sob o HasTenantScope. A
     * página e os agregados precisam recortar exatamente o mesmo conjunto,
     * então os dois saem daqui.
     */
    private function filtered(?string $professionalId, ?string $period): Builder
    {
        return Commission::query()
            ->when($professionalId, fn (Builder $q) => $q->where('professional_id', $professionalId))
            ->when($period, fn (Builder $q) => $q->where('period', $period));
    }
}
