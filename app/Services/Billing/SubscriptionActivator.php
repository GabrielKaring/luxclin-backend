<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\DTOs\Billing\GatewaySubscription;
use App\DTOs\Billing\GatewaySubscriptionCheckout;
use App\Enums\PaymentConfirmation;
use App\Enums\SubscriptionSource;
use App\Enums\SubscriptionStatus;
use App\Models\BillingCheckout;
use App\Models\BillingPrice;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Repositories\Contracts\BillingAuditRepositoryInterface;
use App\Repositories\Contracts\BillingCheckoutRepositoryInterface;
use App\Repositories\Contracts\BillingPaymentRepositoryInterface;
use App\Repositories\Contracts\ClinicSubscriptionRepositoryInterface;
use App\Services\Clinic\ClinicAccessService;
use App\Services\Clinic\ClinicTrialService;
use Carbon\CarbonImmutable;

class SubscriptionActivator
{
    public function __construct(
        private readonly BillingCheckoutRepositoryInterface $checkouts,
        private readonly ClinicSubscriptionRepositoryInterface $subscriptions,
        private readonly BillingPaymentRepositoryInterface $payments,
        private readonly BillingAuditRepositoryInterface $audit,
        private readonly ClinicTrialService $trials,
        private readonly ClinicAccessService $access,
        private readonly EntitlementService $entitlements,
        private readonly SubscriptionCreditCalculator $credits,
        private readonly BillingNoticeService $notices,
    ) {}

    public function activate(Clinic $clinic, BillingCheckout $checkout, GatewaySubscriptionCheckout $paid, GatewaySubscription $kept, ?ClinicSubscription $current, BillingPrice $price, ?string $gatewayPaymentId): void
    {
        $from = $clinic->access_status;
        $start = $kept->createdAt->min(CarbonImmutable::now());
        $credited = $this->credits->creditedSeconds($clinic, $current, $checkout, $price, $start);
        $subscription = null;

        $subscribe = function () use ($clinic, $checkout, $kept, $current, $start, $credited, &$subscription): ClinicSubscription {
            if ($current !== null) {
                $this->subscriptions->end($current, now());
            }

            return $subscription = $this->subscriptions->create([
                'clinic_id' => $clinic->id,
                'plan' => $checkout->plan,
                'interval' => $checkout->interval,
                'source' => SubscriptionSource::Gateway,
                'status' => SubscriptionStatus::Active,
                'billing_price_id' => $checkout->billing_price_id,
                'amount_cents' => $checkout->amount_cents,
                'current_period_start' => $start,
                'current_period_end' => $checkout->interval->after($start)->addSeconds($credited),
                'gateway_subscription_id' => $kept->id,
                'gateway_customer_id' => $checkout->gateway_customer_id,
                'gateway_anchored_at' => $kept->createdAt,
            ]);
        };

        $clinic = $this->entitlements->trackFinancialModuleSince(
            $clinic,
            fn (): Clinic => $clinic->access_status->isConvertible()
                ? $this->trials->convertLocked($clinic, $subscribe)
                : $this->access->refreshStatus($clinic, $subscribe()),
        );

        $payment = $this->payments->create([
            'clinic_id' => $clinic->id,
            'clinic_subscription_id' => $subscription->id,
            'billing_checkout_id' => $checkout->id,
            'billing_price_id' => $price->id,
            'gateway_checkout_id' => $checkout->gateway_checkout_id,
            'gateway_payment_id' => $gatewayPaymentId,
            'amount_cents' => $paid->paidAmountCents,
            'method' => $kept->method,
            'receipt_url' => $paid->receiptUrl,
            'paid_at' => $start,
        ]);

        $this->checkouts->markPaid($checkout);
        $this->audit->recordSubscriptionActivated($clinic, $from, $subscription, $payment, $credited);
        $this->notices->paymentConfirmed(
            $clinic,
            $payment,
            $price,
            PaymentConfirmation::ofCheckout($checkout->purpose),
            $subscription->current_period_start,
            $subscription->current_period_end,
        );
    }
}
