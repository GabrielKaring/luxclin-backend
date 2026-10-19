<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\CommissionStatus;
use App\Models\Commission;
use App\Repositories\Contracts\CommissionRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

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
        return $this->withExtractShape($this->filtered($professionalId, $period))->paginate(20);
    }

    /**
     * A exportação sobrescreve as relações para incluir o registro removido: a
     * comissão de um procedimento já excluído do catálogo continua no período,
     * e sem o nome a linha chegaria ao contador sem dizer do que se trata.
     *
     * @return Collection<int, Commission>
     */
    public function allForPeriod(?string $professionalId = null, ?string $period = null): Collection
    {
        return $this->withExtractShape($this->filtered($professionalId, $period))
            ->with([
                'professional' => fn (BelongsTo $relation) => $relation->withTrashed()->select('id', 'name', 'deleted_at'),
                'procedure' => fn (BelongsTo $relation) => $relation->withTrashed()->select('id', 'name', 'deleted_at'),
            ])
            ->get();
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

    /**
     * Forma do extrato sobre a query base. A página e a exportação descrevem o
     * mesmo extrato, então divergir aqui faria o CSV contar uma história
     * diferente da que a tela conta.
     */
    private function withExtractShape(Builder $query): Builder
    {
        return $query
            ->with(['professional:id,name', 'procedure:id,name', 'appointment:id,starts_at'])
            ->orderByDesc('created_at');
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
