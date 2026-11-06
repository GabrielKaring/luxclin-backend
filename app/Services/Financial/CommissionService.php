<?php

declare(strict_types=1);

namespace App\Services\Financial;

use App\DTOs\Financial\CommissionListData;
use App\DTOs\Financial\FinancialScope;
use App\Enums\CommissionStatus;
use App\Enums\CommissionType;
use App\Enums\PermissionName;
use App\Enums\PlanModule;
use App\Models\Appointment;
use App\Models\Commission;
use App\Models\User;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use App\Repositories\Contracts\CommissionRepositoryInterface;
use App\Services\Billing\EntitlementService;
use App\Services\Clinic\ClinicProfile;
use App\Support\DayPeriod;
use App\Support\Money;
use App\Support\MonthPeriod;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CommissionService
{
    public function __construct(
        private readonly CommissionRepositoryInterface $commissions,
        private readonly ClinicProfile $clinic,
        private readonly AppointmentRepositoryInterface $appointments,
        private readonly EntitlementService $entitlements,
    ) {}

    public function list(User $actor, ?string $professionalId = null, ?string $period = null): CommissionListData
    {
        $scope = $this->scopeFor($actor, $professionalId, $period);

        return new CommissionListData(
            commissions: $this->commissions->paginate($scope->professionalId, $scope->period),
            totals: $this->totalsFor($actor->clinic_id, $scope->professionalId, $scope->period),
        );
    }

    /**
     * @return Collection<int, Commission>
     */
    public function extractForPeriod(User $actor, ?string $professionalId = null, ?string $period = null): Collection
    {
        $scope = $this->scopeFor($actor, $professionalId, $period);

        return $this->commissions->allForPeriod($scope->professionalId, $scope->period);
    }

    public function scopeFor(User $actor, ?string $professionalId = null, ?string $period = null): FinancialScope
    {
        if (! $this->hasFullAccess($actor)) {
            $professionalId = $actor->id;
        }

        return new FinancialScope(
            professionalId: $professionalId,
            period: $period ?? $this->clinic->monthFor($actor->clinic_id, null)->value,
        );
    }

    /**
     * Totais do conjunto filtrado inteiro. O período só está fechado quando
     * existe comissão e nenhuma delas continua aberta — período vazio segue
     * aberto, sem data de pagamento, porque ainda pode receber lançamentos.
     *
     * Sem o uses_commission nos totais, o cliente não distingue clínica sem
     * comissão de mês sem atendimento.
     *
     * @return array{period: string, total_amount: float, commissions_count: int, period_status: string, paid_at: ?string, uses_commission: bool}
     */
    private function totalsFor(string $clinicId, ?string $professionalId, string $period): array
    {
        $aggregates = $this->commissions->aggregate($professionalId, $period);

        $isClosed = $aggregates['commissions_count'] > 0 && $aggregates['open_count'] === 0;

        return [
            'period' => $period,
            'total_amount' => $aggregates['total_amount'],
            'commissions_count' => $aggregates['commissions_count'],
            'period_status' => ($isClosed ? CommissionStatus::Paid : CommissionStatus::Open)->value,
            'paid_at' => $isClosed && $aggregates['last_paid_at'] !== null
                ? Carbon::parse($aggregates['last_paid_at'])->toISOString()
                : null,
            'uses_commission' => $this->clinic->usesCommission($clinicId),
        ];
    }

    // Atendimento de antes do módulo financeiro não gera comissão: um rascunho antigo
    // finalizado depois de um upgrade não vira repasse de um período que não foi pago.
    public function generatesCommissionFor(Appointment $appointment): bool
    {
        $clinic = $appointment->clinic ?? throw new DomainException(
            "Clínica do agendamento {$appointment->id} não encontrada."
        );

        return $clinic->uses_commission
            && $this->entitlements->financialModuleCovers($clinic, $appointment->starts_at);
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
            'period' => $this->monthOf($appointment)->format('Y-m'),
            'status' => CommissionStatus::Open,
        ]);
    }

    public function visibleAmountFor(User $actor, Commission $commission): ?string
    {
        $seesAmount = $this->hasFullAccess($actor)
            || ($commission->professional_id === $actor->id && $actor->can(PermissionName::FinancialViewOwnCommissions->value));

        return $seesAmount ? $commission->amount : null;
    }

    // Comissões, abertas e pagas, dos atendimentos de quem pergunta que começam no dia. Nulo quando a
    // clínica não trabalha com comissão ou quem pergunta não vê a própria.
    public function ownAmountOn(User $actor, DayPeriod $day): ?string
    {
        if (! $this->seesOwnCommission($actor)) {
            return null;
        }

        return Money::decimal(
            $this->commissions->sumAmountForProfessionalStartingBetween($actor->clinic_id, $actor->id, $day->start, $day->end())
        );
    }

    // Comissões, abertas e pagas, de quem pergunta no período do mês: o mesmo recorte do extrato.
    public function ownAmountForPeriod(User $actor, MonthPeriod $month): ?string
    {
        if (! $this->seesOwnCommission($actor)) {
            return null;
        }

        return Money::decimal(
            $this->commissions->sumAmountsForPeriod($actor->clinic_id, $month->value, $actor->id)['total']
        );
    }

    public function calculate(CommissionType $type, float $commissionValue, float $price): float
    {
        return $type->applyTo($commissionValue, $price);
    }

    public function closePeriod(string $clinicId, string $period): array
    {
        if (! $this->worksWithCommission($clinicId)) {
            throw ValidationException::withMessages(['period' => 'Esta clínica não trabalha com comissão.']);
        }

        return DB::transaction(function () use ($clinicId, $period): array {
            $openCommissions = $this->commissions->lockOpenForPeriod($clinicId, $period);

            if ($openCommissions->isEmpty()) {
                throw ValidationException::withMessages(['period' => 'Não há comissão em aberto neste período.']);
            }

            $this->commissions->closeCommissions($openCommissions);

            return [
                'total_commissions' => $openCommissions->count(),
                'total_amount' => round((float) $openCommissions->sum('amount'), 2),
                'professionals_count' => $openCommissions->pluck('professional_id')->unique()->count(),
            ];
        });
    }

    public function getSummary(string $clinicId, ?string $period = null, ?string $professionalId = null): array
    {
        $month = $this->clinic->monthFor($clinicId, $period);

        $grossRevenue = round(
            $this->appointments->sumCompletedPriceBetween(
                $clinicId,
                $month->start,
                $month->end(),
                $professionalId,
            ),
            2,
        );
        $commissions = $this->commissions->sumAmountsForPeriod($clinicId, $month->value, $professionalId);

        return [
            'period' => $month->value,
            'gross_revenue' => $grossRevenue,
            'total_commissions' => $commissions['total'],
            'paid_commissions' => $commissions['paid'],
            'open_commissions' => $commissions['open'],
            'net_profit' => round($grossRevenue - $commissions['total'], 2),
            'uses_commission' => $this->clinic->usesCommission($clinicId),
        ];
    }

    public function tracksCommissionIn(string $clinicId, string $period): bool
    {
        return $this->worksWithCommission($clinicId)
            || $this->commissions->existsForPeriod($clinicId, $period);
    }

    private function seesOwnCommission(User $actor): bool
    {
        return $this->worksWithCommission($actor->clinic_id)
            && $actor->can(PermissionName::FinancialViewOwnCommissions->value);
    }

    private function worksWithCommission(string $clinicId): bool
    {
        return $this->clinic->usesCommission($clinicId)
            && $this->entitlements->hasModuleInClinic($clinicId, PlanModule::Financial);
    }

    private function monthOf(Appointment $appointment): CarbonInterface
    {
        return Carbon::parse($appointment->starts_at)->setTimezone($this->clinic->timezoneOf($appointment->clinic_id));
    }

    private function hasFullAccess(User $actor): bool
    {
        return $actor->can('financial.view-reports');
    }
}
