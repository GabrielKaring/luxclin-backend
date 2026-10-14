<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\DTOs\Billing\SyncDecision;
use App\DTOs\Billing\SyncHint;
use App\Enums\CheckoutStatus;
use App\Enums\OperatorAlertType;
use App\Enums\SubscriptionStatus;
use App\Enums\SubscriptionSyncOutcome;
use App\Jobs\CancelReplacedSubscription;
use App\Jobs\CancelUnexpectedSubscription;
use App\Models\BillingCheckout;
use App\Repositories\Contracts\BillingCheckoutRepositoryInterface;
use App\Repositories\Contracts\BillingPaymentRepositoryInterface;
use App\Repositories\Contracts\ClinicSubscriptionRepositoryInterface;
use App\Services\Billing\Contracts\PaymentGatewayInterface;
use App\Services\Observability\OperatorAlerter;
use App\Services\Observability\PiiScrubber;
use Illuminate\Support\Facades\Log;
use Throwable;

class SubscriptionSynchronizer
{
    public function __construct(
        private readonly BillingCheckoutRepositoryInterface $checkouts,
        private readonly ClinicSubscriptionRepositoryInterface $subscriptions,
        private readonly BillingPaymentRepositoryInterface $payments,
        private readonly PaymentGatewayInterface $gateway,
        private readonly OperatorAlerter $alerter,
        private readonly GatewayCancellationService $gatewayCancellations,
        private readonly GatewayCheckoutDecider $decider,
    ) {}

    public function sync(string $gatewayCheckoutId, SyncHint $hint = new SyncHint): SubscriptionSyncOutcome
    {
        $checkout = $this->checkouts->findByGatewayId($gatewayCheckoutId);

        if ($checkout === null) {
            return $this->conclude($this->decider->unknownCheckout($gatewayCheckoutId), $gatewayCheckoutId);
        }

        return $this->settledOutcome($checkout, $hint)
            ?? $this->conclude($this->decider->decide($gatewayCheckoutId, $checkout, $hint), $gatewayCheckoutId);
    }

    // Nunca cancela a assinatura que uma clínica está usando, por mais que o pedido diga que é inesperada.
    public function cancelUnexpected(string $gatewaySubscriptionId, string $gatewayCheckoutId): void
    {
        if ($this->subscriptions->findByGatewayId($gatewaySubscriptionId)?->status === SubscriptionStatus::Active) {
            Log::error('Cancelamento de assinatura inesperada recusado: ela é a assinatura em uso de uma clínica.', [
                'gateway_subscription_id' => $gatewaySubscriptionId,
                'gateway_checkout_id' => $gatewayCheckoutId,
            ]);

            return;
        }

        foreach ($this->gateway->subscriptionsOfCheckout($gatewayCheckoutId) as $subscription) {
            if ($subscription->id === $gatewaySubscriptionId && $subscription->active) {
                $this->gateway->cancelSubscription($gatewaySubscriptionId);

                Log::warning('Assinatura inesperada cancelada no gateway.', [
                    'gateway_subscription_id' => $gatewaySubscriptionId,
                    'gateway_checkout_id' => $gatewayCheckoutId,
                ]);
            }
        }
    }

    // Só cancela a que já foi substituída localmente: a assinatura em uso nunca sai daqui.
    public function cancelReplaced(string $gatewaySubscriptionId): void
    {
        if ($this->subscriptions->findByGatewayId($gatewaySubscriptionId)?->status !== SubscriptionStatus::Ended) {
            Log::error('Cancelamento da assinatura substituída recusado: ela não está encerrada na clínica.', [
                'gateway_subscription_id' => $gatewaySubscriptionId,
            ]);

            return;
        }

        if ($this->gatewayCancellations->cancelIfActive($gatewaySubscriptionId)) {
            Log::info('Assinatura substituída (regularização ou troca de ciclo) cancelada no gateway.', [
                'gateway_subscription_id' => $gatewaySubscriptionId,
            ]);
        }
    }

    public function reportReplacedCancellationFailure(string $gatewaySubscriptionId, Throwable $e): void
    {
        $this->alerter->alert(
            OperatorAlertType::ReplacedSubscriptionNotCanceled,
            $gatewaySubscriptionId,
            'A assinatura que a clínica substituiu (regularização ou troca para o anual) não foi cancelada no gateway depois das tentativas: ela pode cobrar de novo junto com a nova. Cancelar no painel e conferir se houve cobrança a reembolsar.',
            [
                'clinic_id' => $this->subscriptions->findByGatewayId($gatewaySubscriptionId)?->clinic_id,
                'gateway_subscription_id' => $gatewaySubscriptionId,
                'error' => PiiScrubber::text($e->getMessage()),
            ],
        );
    }

    private function settledOutcome(BillingCheckout $checkout, SyncHint $hint): ?SubscriptionSyncOutcome
    {
        return match ($checkout->status) {
            CheckoutStatus::Pending, CheckoutStatus::Discarded => null,
            CheckoutStatus::Rejected => SubscriptionSyncOutcome::Rejected,
            CheckoutStatus::Paid => $this->appliedTo($checkout, $hint),
        };
    }

    private function appliedTo(BillingCheckout $checkout, SyncHint $hint): ?SubscriptionSyncOutcome
    {
        if ($hint->subscriptionId === null) {
            return SubscriptionSyncOutcome::AlreadyApplied;
        }

        if ($this->subscriptions->findActivatedBy($checkout->gateway_checkout_id)?->gateway_subscription_id !== $hint->subscriptionId) {
            return null;
        }

        if ($hint->paymentId !== null) {
            $this->payments->attachGatewayPaymentId($checkout->gateway_checkout_id, $hint->paymentId);
        }

        return SubscriptionSyncOutcome::AlreadyApplied;
    }

    private function conclude(SyncDecision $decision, string $gatewayCheckoutId): SubscriptionSyncOutcome
    {
        foreach ($decision->cancel as $subscriptionId) {
            CancelUnexpectedSubscription::dispatch($subscriptionId, $gatewayCheckoutId)->afterCommit();
        }

        foreach ($decision->replaced as $subscriptionId) {
            CancelReplacedSubscription::dispatch($subscriptionId)->afterCommit();
        }

        $subscriptionIds = [...$decision->cancel, ...$decision->charging];

        if ($decision->alert !== null) {
            $this->alerter->alert($decision->alert, $gatewayCheckoutId, $decision->reason ?? $decision->alert->title(), [
                'clinic_id' => $decision->clinicId,
                'gateway_checkout_id' => $gatewayCheckoutId,
                'gateway_subscription_ids' => $subscriptionIds === [] ? null : implode(', ', $subscriptionIds),
            ]);
        }

        return $decision->outcome;
    }
}
