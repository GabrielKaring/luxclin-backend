<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\DTOs\Billing\GatewaySubscription;
use App\Enums\OperatorAlertType;
use App\Enums\SubscriptionStatus;
use App\Enums\SubscriptionSyncOutcome;
use App\Exceptions\PaymentGatewayUnavailableException;
use App\Models\ClinicSubscription;
use App\Repositories\Contracts\BillingAuditRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\ClinicSubscriptionRepositoryInterface;
use App\Services\Billing\Contracts\PaymentGatewayInterface;
use App\Services\Clinic\ClinicAccessService;
use App\Services\Observability\OperatorAlerter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SubscriptionCancellationSyncService
{
    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly ClinicSubscriptionRepositoryInterface $subscriptions,
        private readonly BillingAuditRepositoryInterface $audit,
        private readonly ClinicAccessService $access,
        private readonly PaymentGatewayInterface $gateway,
        private readonly OperatorAlerter $alerter,
        private readonly BillingNoticeService $notices,
    ) {}

    public function syncCancellation(string $gatewaySubscriptionId, ?string $reportedReason): SubscriptionSyncOutcome
    {
        $subscription = $this->subscriptions->findByGatewayId($gatewaySubscriptionId);

        if ($subscription === null) {
            Log::info('Cancelamento de assinatura que nenhuma clínica tem (como a inesperada que o próprio Luxclin cancelou): nada a fazer.', [
                'gateway_subscription_id' => $gatewaySubscriptionId,
            ]);

            return SubscriptionSyncOutcome::Unmatched;
        }

        if ($this->cancellationSettled($subscription, $reportedReason)) {
            return SubscriptionSyncOutcome::AlreadyApplied;
        }

        $remote = $this->gateway->subscription($gatewaySubscriptionId);

        if ($remote?->active === true) {
            throw PaymentGatewayUnavailableException::cancellationNotConfirmed($gatewaySubscriptionId);
        }

        return $this->applyCancellation($subscription, $remote, $reportedReason);
    }

    // Vale para o evento e para a reconciliação, que já leu a assinatura no gateway.
    public function applyCancellation(ClinicSubscription $subscription, ?GatewaySubscription $remote, ?string $reportedReason): SubscriptionSyncOutcome
    {
        if ($remote === null || $remote->customerId !== $subscription->gateway_customer_id) {
            $this->alerter->alert(
                OperatorAlertType::SubscriptionDiverged,
                (string) $subscription->gateway_subscription_id,
                'Cancelamento de assinatura que o gateway não mostra como da clínica (não existe ou é de outro cliente): nada foi mudado, conferir no gateway.',
                ['clinic_id' => $subscription->clinic_id, 'gateway_subscription_id' => $subscription->gateway_subscription_id],
            );

            return SubscriptionSyncOutcome::Rejected;
        }

        return DB::transaction(function () use ($subscription, $reportedReason): SubscriptionSyncOutcome {
            $clinic = $this->clinics->findForUpdate($subscription->clinic_id);
            $subscription = $this->subscriptions->findByGatewayIdForUpdate((string) $subscription->gateway_subscription_id);

            if ($clinic === null || $subscription === null) {
                return SubscriptionSyncOutcome::Unmatched;
            }

            if ($this->cancellationSettled($subscription, $reportedReason)) {
                return SubscriptionSyncOutcome::AlreadyApplied;
            }

            $from = $clinic->access_status;
            $subscription = $this->subscriptions->update($subscription, [
                'canceled_at' => $subscription->canceled_at ?? now(),
                'gateway_cancel_reason' => $reportedReason,
            ]);
            $clinic = $this->access->refreshStatus($clinic, $subscription);
            $this->audit->recordSubscriptionCanceled($clinic, $from, $subscription, $reportedReason);
            $this->notices->canceled($subscription);

            return SubscriptionSyncOutcome::Recorded;
        });
    }

    // A reconciliação que descobre antes o cancelamento pelo gateway não sabe o motivo: o evento que chega
    // depois o completa, porque é ele que decide a régua. O cancelamento pelo owner fica como está.
    private function cancellationSettled(ClinicSubscription $subscription, ?string $reportedReason): bool
    {
        if ($subscription->status === SubscriptionStatus::Ended) {
            return true;
        }

        return $subscription->canceled_at !== null
            && ($reportedReason === null || $subscription->canceled_by_user_id !== null || $subscription->gateway_cancel_reason !== null);
    }
}
