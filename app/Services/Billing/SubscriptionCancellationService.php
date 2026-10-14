<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Enums\CancellationReason;
use App\Enums\SubscriptionSource;
use App\Enums\SubscriptionStatus;
use App\Exceptions\ResourceConflictException;
use App\Models\ClinicSubscription;
use App\Models\User;
use App\Repositories\Contracts\BillingAuditRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\ClinicSubscriptionRepositoryInterface;
use App\Services\Clinic\ClinicAccessService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

class SubscriptionCancellationService
{
    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly ClinicSubscriptionRepositoryInterface $subscriptions,
        private readonly BillingAuditRepositoryInterface $audit,
        private readonly ClinicAccessService $access,
        private readonly CheckoutService $checkouts,
        private readonly EntitlementService $entitlements,
        private readonly ScheduledPlanChangeService $scheduledChanges,
        private readonly GatewayCancellationService $gatewayCancellations,
        private readonly BillingNoticeService $notices,
    ) {}

    // A assinatura é cancelada no gateway na hora, para nada mais ser cobrado; o acesso segue até o fim
    // do período pago. Sob o lock do checkout: o pendente aberto (upgrade, troca de ciclo, regularização)
    // é descartado antes, e o que acabou de ser pago no gateway barra o cancelamento.
    public function cancel(User $owner, CancellationReason $reason, ?string $comment): void
    {
        $clinicId = $owner->clinic_id ?? throw new ModelNotFoundException;

        $this->checkouts->underClinicLock($clinicId, function () use ($clinicId, $owner, $reason, $comment): void {
            $clinic = $this->clinics->find($clinicId) ?? throw new ModelNotFoundException;
            $this->ensureCancelable($this->access->subscriptionOf($clinic));
            $this->checkouts->discardPendingOf($clinicId);

            DB::transaction(function () use ($clinicId, $owner, $reason, $comment): void {
                $clinic = $this->clinics->findForUpdate($clinicId) ?? throw new ModelNotFoundException;
                $subscription = $this->ensureCancelable($this->subscriptions->currentFor($clinicId));

                // O plano menor já cobrado e vencido é gravado antes: a trilha registra o plano que a clínica vê.
                if ($this->scheduledChanges->applyIfDue($clinic, $subscription, now()) !== null) {
                    $clinic = $this->clinics->find($clinicId) ?? $clinic;
                }

                $subscription = $this->subscriptions->findForUpdate($subscription->id) ?? $subscription;
                $from = $clinic->access_status;
                $undonePlan = $this->entitlements->awaitsPeriodEnd($subscription) ? null : $subscription->scheduled_plan;

                // Em atraso, o cancelamento cai depois do fim do período: a clínica segue a régua do atraso,
                // e o cancelamento só para as retentativas do gateway.
                $subscription = $this->subscriptions->update($subscription, [
                    'canceled_at' => now(),
                    'canceled_by_user_id' => $owner->id,
                    'cancellation_reason' => $reason,
                    'cancellation_comment' => $comment,
                    ...$this->withoutPendingChange($subscription),
                ]);

                $clinic = $this->access->refreshStatus($clinic, $subscription);
                $this->audit->recordCancellationRequested($clinic, $from, $subscription, $owner, $undonePlan);
                $this->notices->cancellationScheduled($subscription);

                // Dentro da transação: o gateway fora desfaz o cancelamento local e o owner tenta de novo.
                $this->gatewayCancellations->cancelIfActive((string) $subscription->gateway_subscription_id);
            });
        });
    }

    private function ensureCancelable(?ClinicSubscription $subscription): ClinicSubscription
    {
        if ($subscription?->source !== SubscriptionSource::Gateway
            || $subscription->status !== SubscriptionStatus::Active
            || $subscription->gateway_subscription_id === null) {
            throw new ResourceConflictException('A clínica não tem assinatura paga para cancelar.');
        }

        if ($subscription->canceled_at !== null) {
            throw new ResourceConflictException('A assinatura já está cancelada.');
        }

        return $subscription;
    }

    // A troca que o gateway já cobrou (o plano menor do período seguinte) continua valendo; a que ainda
    // não foi cobrada, e o upgrade pago à espera da renovação, morrem com a assinatura no gateway.
    private function withoutPendingChange(ClinicSubscription $subscription): array
    {
        if ($this->entitlements->awaitsPeriodEnd($subscription)) {
            return [];
        }

        return [
            'scheduled_plan' => null,
            'scheduled_interval' => null,
            'scheduled_change_at' => null,
            'gateway_plan_change_price_id' => null,
            'gateway_plan_change_id' => null,
        ];
    }
}
