<?php

declare(strict_types=1);

namespace App\Services\Financial;

use App\DTOs\Financial\CommissionListData;
use App\DTOs\Financial\FinancialScope;
use App\Enums\CommissionStatus;
use App\Enums\CommissionType;
use App\Models\Appointment;
use App\Models\Commission;
use App\Models\User;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use App\Repositories\Contracts\CommissionRepositoryInterface;
use App\Services\Clinic\ClinicProfile;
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
    ) {}

    /**
     * Extrato de comissões. Quem não tem a visão de gestão
     * (financial.view-reports, restrita a owner/admin) enxerga apenas as
     * próprias comissões: o professional_id recebido é ignorado, e não
     * recusado, para que a tela do profissional não precise conhecer a regra.
     *
     * Sem período informado, o extrato é o do mês corrente — como no resumo —
     * para que os totais sempre descrevam um mês concreto.
     */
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

    /**
     * Recorte que o domínio concede a este ator, resolvido uma única vez.
     *
     * É público porque a exportação monta quatro blocos sobre o mesmo recorte:
     * se cada um resolvesse o filtro por conta própria, o resumo descreveria a
     * clínica inteira enquanto o extrato traria só um profissional.
     */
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

    public function calculate(CommissionType $type, float $commissionValue, float $price): float
    {
        return $type->applyTo($commissionValue, $price);
    }

    public function closePeriod(string $clinicId, string $period): array
    {
        if (! $this->clinic->usesCommission($clinicId)) {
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

    /**
     * Resumo do período. Assim como o extrato, período ausente é o mês
     * corrente — o default é do domínio, não da borda HTTP.
     *
     * Fora do mês que trata comissão, os totais saem zero e o líquido é o
     * bruto. O filtro de profissional recorta os valores, mas não decide isso.
     */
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
        $commissions = $this->tracksCommissionIn($clinicId, $month->value)
            ? $this->commissions->sumAmountsForPeriod($clinicId, $month->value, $professionalId)
            : ['total' => 0.0, 'paid' => 0.0, 'open' => 0.0];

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

    /**
     * Vale também para o mês com comissão gravada antes de desligar o recurso,
     * contada na clínica inteira para que o formato não varie com o filtro.
     */
    public function tracksCommissionIn(string $clinicId, string $period): bool
    {
        return $this->clinic->usesCommission($clinicId)
            || $this->commissions->existsForPeriod($clinicId, $period);
    }

    /** A competência é o mês em que a clínica viveu o atendimento, não o do relógio UTC. */
    private function monthOf(Appointment $appointment): CarbonInterface
    {
        return Carbon::parse($appointment->starts_at)->setTimezone($this->clinic->timezoneOf($appointment->clinic_id));
    }

    /**
     * Só quem enxerga o financeiro da clínica inteira pode filtrar por outro
     * profissional. A permissão é a mesma que guarda o resumo e o fechamento,
     * então a lista de papéis vive apenas no RolesAndPermissionsSeeder.
     */
    private function hasFullAccess(User $actor): bool
    {
        return $actor->can('financial.view-reports');
    }
}
