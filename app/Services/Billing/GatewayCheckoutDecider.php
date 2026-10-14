<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\DTOs\Billing\GatewaySubscription;
use App\DTOs\Billing\GatewaySubscriptionCheckout;
use App\DTOs\Billing\SyncDecision;
use App\DTOs\Billing\SyncHint;
use App\Enums\BillingInterval;
use App\Enums\CheckoutPurpose;
use App\Enums\CheckoutStatus;
use App\Enums\ClinicAccessStatus;
use App\Enums\OperatorAlertType;
use App\Enums\SubscriptionSource;
use App\Enums\SubscriptionSyncOutcome;
use App\Exceptions\PaymentGatewayUnavailableException;
use App\Models\BillingCheckout;
use App\Models\BillingPrice;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Repositories\Contracts\BillingCheckoutRepositoryInterface;
use App\Repositories\Contracts\BillingPriceRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\ClinicSubscriptionRepositoryInterface;
use App\Services\Billing\Contracts\PaymentGatewayInterface;
use App\Services\Clinic\ClinicAccessService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class GatewayCheckoutDecider
{
    private const SECOND_SUBSCRIPTION = 'Segunda assinatura gerada pelo mesmo checkout: cancelamento pedido ao gateway, conferir o reembolso manual.';

    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly BillingCheckoutRepositoryInterface $checkouts,
        private readonly BillingPriceRepositoryInterface $prices,
        private readonly ClinicSubscriptionRepositoryInterface $subscriptions,
        private readonly ClinicAccessService $access,
        private readonly PaymentGatewayInterface $gateway,
        private readonly UpgradeChargeService $upgradeCharges,
        private readonly SubscriptionActivator $activator,
    ) {}

    // Confere o checkout no gateway fora da transação; a decisão é tomada com a clínica e o checkout travados.
    public function decide(string $gatewayCheckoutId, BillingCheckout $checkout, SyncHint $hint): SyncDecision
    {
        $chargesOnce = $checkout->purpose->chargesOnce();
        $paid = $chargesOnce
            ? $this->gateway->oneTimeCheckout($gatewayCheckoutId)
            : $this->gateway->subscriptionCheckout($gatewayCheckoutId);

        if ($paid->pending) {
            throw PaymentGatewayUnavailableException::notConfirmedYet($gatewayCheckoutId);
        }

        if (! $paid->paid) {
            return DB::transaction(fn (): SyncDecision => $this->refuseUnpaid($gatewayCheckoutId));
        }

        if ($chargesOnce) {
            return DB::transaction(fn (): SyncDecision => $this->upgradeCharges->decide($gatewayCheckoutId, $checkout->clinic_id, $paid));
        }

        return $this->decideSubscription($gatewayCheckoutId, $checkout, $paid, $hint);
    }

    public function unknownCheckout(string $gatewayCheckoutId): SyncDecision
    {
        $active = $this->activeIds($this->gateway->subscriptionsOfCheckout($gatewayCheckoutId));

        if ($active === []) {
            Log::warning('Webhook de pagamento para checkout desconhecido, sem assinatura ativa no gateway: nada a fazer.', [
                'gateway_checkout_id' => $gatewayCheckoutId,
            ]);

            return new SyncDecision(SubscriptionSyncOutcome::Unmatched);
        }

        return new SyncDecision(
            SubscriptionSyncOutcome::Unmatched,
            alert: OperatorAlertType::UnmatchedPayment,
            reason: 'Assinatura paga no gateway sem checkout correspondente: cancelamento pedido ao gateway, conferir o reembolso manual.',
            cancel: $active,
        );
    }

    private function decideSubscription(string $gatewayCheckoutId, BillingCheckout $checkout, GatewaySubscriptionCheckout $paid, SyncHint $hint): SyncDecision
    {
        $subscriptions = $this->gateway->subscriptionsOfCheckout($gatewayCheckoutId);

        if ($subscriptions === []) {
            throw PaymentGatewayUnavailableException::paidWithoutSubscription($gatewayCheckoutId);
        }

        $price = $this->prices->find($checkout->billing_price_id);

        return DB::transaction(
            fn (): SyncDecision => $this->decideLocked($gatewayCheckoutId, $checkout->clinic_id, $paid, $subscriptions, $price, $hint),
        );
    }

    private function refuseUnpaid(string $gatewayCheckoutId): SyncDecision
    {
        $checkout = $this->checkouts->findByGatewayIdForUpdate($gatewayCheckoutId);

        return match ($checkout?->status) {
            null => new SyncDecision(SubscriptionSyncOutcome::Unmatched),
            CheckoutStatus::Pending => $this->reject($checkout, 'O gateway não dá o checkout como pago.'),
            CheckoutStatus::Paid => new SyncDecision(SubscriptionSyncOutcome::AlreadyApplied, $checkout->clinic_id),
            CheckoutStatus::Discarded => new SyncDecision(SubscriptionSyncOutcome::Unmatched, $checkout->clinic_id),
            CheckoutStatus::Rejected => new SyncDecision(SubscriptionSyncOutcome::Rejected, $checkout->clinic_id),
        };
    }

    private function decideLocked(string $gatewayCheckoutId, string $clinicId, GatewaySubscriptionCheckout $paid, array $subscriptions, ?BillingPrice $price, SyncHint $hint): SyncDecision
    {
        $clinic = $this->clinics->findForUpdate($clinicId);
        $checkout = $this->checkouts->findByGatewayIdForUpdate($gatewayCheckoutId);

        if ($clinic === null || $checkout === null) {
            return new SyncDecision(
                SubscriptionSyncOutcome::Unmatched,
                $clinicId,
                OperatorAlertType::UnmatchedPayment,
                'Assinatura paga no gateway para clínica que não existe mais: cancelamento pedido ao gateway, conferir o reembolso manual.',
                $this->activeIds($subscriptions),
            );
        }

        return match ($checkout->status) {
            CheckoutStatus::Paid => $this->extrasOfPaid($clinic, $checkout, $subscriptions),
            CheckoutStatus::Discarded => new SyncDecision(
                SubscriptionSyncOutcome::Unmatched,
                $clinic->id,
                OperatorAlertType::UnexpectedSubscription,
                'Checkout descartado foi pago: cancelamento da assinatura gerada pedido ao gateway, conferir o reembolso manual.',
                $this->activeIds($subscriptions),
            ),
            CheckoutStatus::Rejected => new SyncDecision(SubscriptionSyncOutcome::Rejected, $clinic->id),
            CheckoutStatus::Pending => $this->activateOrRefuse($clinic, $checkout, $paid, $subscriptions, $price, $hint),
        };
    }

    private function extrasOfPaid(Clinic $clinic, BillingCheckout $checkout, array $subscriptions): SyncDecision
    {
        $kept = $this->subscriptions->findActivatedBy($checkout->gateway_checkout_id)?->gateway_subscription_id;
        $extras = $this->activeIds($this->without($subscriptions, $kept));

        return new SyncDecision(
            SubscriptionSyncOutcome::AlreadyApplied,
            $clinic->id,
            $extras === [] ? null : OperatorAlertType::UnexpectedSubscription,
            self::SECOND_SUBSCRIPTION,
            $extras,
        );
    }

    private function activateOrRefuse(Clinic $clinic, BillingCheckout $checkout, GatewaySubscriptionCheckout $paid, array $subscriptions, ?BillingPrice $price, SyncHint $hint): SyncDecision
    {
        $kept = $this->oldest($subscriptions);
        $refusal = $this->refusalOf($checkout, $paid, $kept, $price);

        if ($refusal !== null) {
            $charging = $this->activeIds($subscriptions);

            return $this->reject($checkout, $refusal.($charging === []
                ? ' O checkout foi pago: conferir e reembolsar à mão.'
                : ' A assinatura continua ativa e cobrando no gateway: cancelar e reembolsar à mão.'), $charging);
        }

        $current = $this->subscriptions->currentFor($clinic->id);
        $replaced = [];

        if ($current?->source === SubscriptionSource::Gateway && $current->canceled_at === null) {
            if (! $this->regularizes($clinic, $checkout, $current) && ! $this->switchesInterval($checkout, $current)) {
                $this->checkouts->discard($checkout, now());

                return new SyncDecision(
                    SubscriptionSyncOutcome::Unmatched,
                    $clinic->id,
                    OperatorAlertType::UnexpectedSubscription,
                    $this->duplicateReason($checkout->purpose),
                    $this->activeIds($subscriptions),
                );
            }

            $replaced = [$current->gateway_subscription_id];
        }

        $this->activator->activate($clinic, $checkout, $paid, $kept, $current, $price, $hint->paymentOf($kept->id));
        $extras = $this->activeIds($this->without($subscriptions, $kept->id));

        return new SyncDecision(
            SubscriptionSyncOutcome::Activated,
            $clinic->id,
            $extras === [] ? null : OperatorAlertType::UnexpectedSubscription,
            self::SECOND_SUBSCRIPTION,
            $extras,
            replaced: $replaced,
        );
    }

    private function regularizes(Clinic $clinic, BillingCheckout $checkout, ClinicSubscription $current): bool
    {
        return $checkout->purpose === CheckoutPurpose::Regularization
            && $this->access->statusAt($clinic, $current, now()) !== ClinicAccessStatus::Active;
    }

    private function switchesInterval(BillingCheckout $checkout, ClinicSubscription $current): bool
    {
        return $checkout->purpose === CheckoutPurpose::IntervalSwitch
            && $current->interval === BillingInterval::Monthly
            && $checkout->interval === BillingInterval::Annual;
    }

    private function duplicateReason(CheckoutPurpose $purpose): string
    {
        return match ($purpose) {
            CheckoutPurpose::Regularization => 'Assinatura paga para regularizar uma clínica que já voltou a ficar em dia pela assinatura antiga: cancelamento da nova pedido ao gateway, conferir o reembolso manual.',
            CheckoutPurpose::IntervalSwitch => 'Assinatura anual paga para trocar de ciclo numa clínica que já está no anual (o anual foi pago duas vezes): cancelamento da nova pedido ao gateway, conferir o reembolso manual da segunda.',
            CheckoutPurpose::New,
            CheckoutPurpose::Reactivation,
            CheckoutPurpose::UpgradeCharge => 'Assinatura paga para clínica que já tem assinatura ativa no gateway: cancelamento da nova pedido ao gateway, conferir o reembolso manual.',
        };
    }

    private function reject(BillingCheckout $checkout, string $reason, array $charging = []): SyncDecision
    {
        $this->checkouts->markRejected($checkout);

        return new SyncDecision(SubscriptionSyncOutcome::Rejected, $checkout->clinic_id, OperatorAlertType::PaymentRejected, $reason, charging: $charging);
    }

    private function refusalOf(BillingCheckout $checkout, GatewaySubscriptionCheckout $paid, GatewaySubscription $kept, ?BillingPrice $price): ?string
    {
        return match (true) {
            $paid->customerId !== $checkout->gateway_customer_id
                || $kept->customerId !== $checkout->gateway_customer_id => 'O cliente do pagamento no gateway não é o do checkout.',
            $paid->amountCents !== $checkout->amount_cents
                || $paid->paidAmountCents !== $checkout->amount_cents
                || $kept->amountCents !== $checkout->amount_cents => 'O valor pago no gateway não é o do checkout.',
            $price?->gateway_product_id === null
                || $paid->productIds !== [$price->gateway_product_id] => 'O produto pago no gateway não é o do checkout.',
            ! $kept->active => 'A assinatura gerada pelo checkout não está ativa no gateway.',
            default => null,
        };
    }

    private function oldest(array $subscriptions): GatewaySubscription
    {
        usort($subscriptions, fn (GatewaySubscription $a, GatewaySubscription $b): int => [$a->createdAt, $a->id] <=> [$b->createdAt, $b->id]);

        return $subscriptions[0];
    }

    private function without(array $subscriptions, ?string $subscriptionId): array
    {
        return array_filter($subscriptions, fn (GatewaySubscription $subscription): bool => $subscription->id !== $subscriptionId);
    }

    private function activeIds(array $subscriptions): array
    {
        return array_values(array_map(
            fn (GatewaySubscription $subscription): string => $subscription->id,
            array_filter($subscriptions, fn (GatewaySubscription $subscription): bool => $subscription->active),
        ));
    }
}
