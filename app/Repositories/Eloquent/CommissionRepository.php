<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\CommissionStatus;
use App\Models\Commission;
use App\Repositories\Contracts\CommissionRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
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
        return Commission::with(['professional:id,name', 'procedure:id,name', 'appointment:id,starts_at'])
            ->when($professionalId, fn ($q) => $q->where('professional_id', $professionalId))
            ->when($period, fn ($q) => $q->where('period', $period))
            ->orderByDesc('created_at')
            ->paginate(20);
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
}
