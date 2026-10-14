<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Enums\PlanCode;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Repositories\Contracts\BillingAuditRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\ClinicSubscriptionRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class ScheduledPlanChangeService
{
    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly ClinicSubscriptionRepositoryInterface $subscriptions,
        private readonly BillingAuditRepositoryInterface $audit,
        private readonly EntitlementService $entitlements,
        private readonly GatewayPlanChangeService $gatewayPlanChanges,
        private readonly BillingNoticeService $notices,
    ) {}

    public function downgrades(ClinicSubscription $subscription, PlanCode $target): bool
    {
        return $subscription->plan->isAbove($target);
    }

    // O plano maior foi pago até o fim local, que fica à frente da cobrança do gateway pelos dias
    // creditados: o menor só vale a partir dele. O upgrade agendado vale na própria cobrança.
    public function effectiveAt(ClinicSubscription $subscription, PlanCode $target, CarbonInterface $now): CarbonInterface
    {
        return $this->downgrades($subscription, $target)
            ? $subscription->current_period_end
            : $this->gatewayPlanChanges->nextChargeAt($subscription, $now) ?? $subscription->current_period_end;
    }

    // O plano menor já vale na leitura desde o fim do período pago; aqui ele é gravado, com a marca do
    // módulo financeiro. Quem chama segura o lock da clínica, numa transação.
    public function applyIfDue(Clinic $clinic, ClinicSubscription $subscription, CarbonInterface $at): ?ClinicSubscription
    {
        $locked = $this->subscriptions->findForUpdate($subscription->id) ?? $subscription;

        if (! $this->entitlements->downgradeDueAt($locked, $at)) {
            return null;
        }

        $from = $locked->plan;

        $locked = $this->entitlements->trackFinancialModuleSince($clinic, fn (): ClinicSubscription => $this->subscriptions->update($locked, [
            'plan' => $locked->scheduled_plan,
            'interval' => $locked->scheduled_interval ?? $locked->interval,
            'scheduled_plan' => null,
            'scheduled_interval' => null,
            'scheduled_change_at' => null,
        ]));

        $this->audit->recordScheduledPlanChangeApplied($clinic, $locked, $from);
        $this->notices->downgraded($locked, $from);

        return $locked;
    }

    // Para quem decide sobre a assinatura fora da rotina e do webhook: o plano menor que a leitura já mostra é
    // gravado antes, com o lock da clínica.
    public function applyDue(Clinic $clinic, ClinicSubscription $subscription): ?ClinicSubscription
    {
        return DB::transaction(fn (): ?ClinicSubscription => $this->applyIfDue(
            $this->clinics->findForUpdate($clinic->id) ?? $clinic,
            $subscription,
            now(),
        ));
    }
}
