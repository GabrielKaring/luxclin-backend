<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\DTOs\Billing\GatewaySubscriptionCheckout;
use App\DTOs\Billing\SyncDecision;
use App\Enums\CheckoutStatus;
use App\Enums\ClinicAccessStatus;
use App\Enums\OperatorAlertType;
use App\Enums\PaymentConfirmation;
use App\Enums\SubscriptionSource;
use App\Enums\SubscriptionStatus;
use App\Enums\SubscriptionSyncOutcome;
use App\Jobs\RequestGatewayPlanChange;
use App\Models\BillingCheckout;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Repositories\Contracts\BillingAuditRepositoryInterface;
use App\Repositories\Contracts\BillingCheckoutRepositoryInterface;
use App\Repositories\Contracts\BillingPaymentRepositoryInterface;
use App\Repositories\Contracts\BillingPriceRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\ClinicSubscriptionRepositoryInterface;
use App\Services\Clinic\ClinicAccessService;

class UpgradeChargeService
{
    private const REFUND = ' A cobrança avulsa foi paga: conferir e reembolsar (avulso pode ser reembolsado no painel ou pela API).';

    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly BillingCheckoutRepositoryInterface $checkouts,
        private readonly ClinicSubscriptionRepositoryInterface $subscriptions,
        private readonly BillingPaymentRepositoryInterface $payments,
        private readonly BillingPriceRepositoryInterface $prices,
        private readonly BillingAuditRepositoryInterface $audit,
        private readonly ClinicAccessService $access,
        private readonly EntitlementService $entitlements,
        private readonly GatewayPlanChangeService $gatewayPlanChanges,
        private readonly BillingNoticeService $notices,
    ) {}

    // Roda na transação do sync, com a cobrança já confirmada como paga no gateway. Aplica uma vez por
    // checkout: o checkout.completed do avulso chega duplicado e sem o pagamento.
    public function decide(string $gatewayCheckoutId, string $clinicId, GatewaySubscriptionCheckout $paid): SyncDecision
    {
        $clinic = $this->clinics->findForUpdate($clinicId);
        $checkout = $this->checkouts->findByGatewayIdForUpdate($gatewayCheckoutId);

        if ($clinic === null || $checkout === null) {
            return new SyncDecision(
                SubscriptionSyncOutcome::Unmatched,
                $clinicId,
                OperatorAlertType::UpgradeChargeUnapplied,
                'Cobrança avulsa de upgrade paga para clínica que não existe mais.'.self::REFUND,
            );
        }

        return match ($checkout->status) {
            CheckoutStatus::Paid => new SyncDecision(SubscriptionSyncOutcome::AlreadyApplied, $clinic->id),
            CheckoutStatus::Rejected => new SyncDecision(SubscriptionSyncOutcome::Rejected, $clinic->id),
            CheckoutStatus::Discarded => new SyncDecision(
                SubscriptionSyncOutcome::Unmatched,
                $clinic->id,
                OperatorAlertType::UpgradeChargeUnapplied,
                'Cobrança avulsa de upgrade descartada (o owner pediu outra troca depois) foi paga: o upgrade não foi aplicado por ela.'.self::REFUND,
            ),
            CheckoutStatus::Pending => $this->applyOrRefuse($clinic, $checkout, $paid),
        };
    }

    private function applyOrRefuse(Clinic $clinic, BillingCheckout $checkout, GatewaySubscriptionCheckout $paid): SyncDecision
    {
        $refusal = $this->refusalOf($checkout, $paid);

        if ($refusal !== null) {
            $this->checkouts->markRejected($checkout);

            return new SyncDecision(SubscriptionSyncOutcome::Rejected, $clinic->id, OperatorAlertType::PaymentRejected, $refusal.self::REFUND);
        }

        $subscription = $this->subscriptions->currentFor($clinic->id);

        if (! $this->stillUpgrades($clinic, $checkout, $subscription)) {
            $this->checkouts->markRejected($checkout);

            return new SyncDecision(
                SubscriptionSyncOutcome::Rejected,
                $clinic->id,
                OperatorAlertType::UpgradeChargeUnapplied,
                'A assinatura mudou depois que a cobrança do upgrade foi aberta (renovou, venceu a cobrança da renovação no gateway, foi trocada, cancelada, entrou em atraso, ganhou troca agendada ou outro upgrade): o upgrade não foi aplicado.'.self::REFUND,
            );
        }

        $this->apply($clinic, $checkout, $subscription, $paid);

        return new SyncDecision(SubscriptionSyncOutcome::Upgraded, $clinic->id);
    }

    private function refusalOf(BillingCheckout $checkout, GatewaySubscriptionCheckout $paid): ?string
    {
        if ($paid->customerId !== $checkout->gateway_customer_id) {
            return 'O cliente da cobrança avulsa no gateway não é o do checkout.';
        }

        if ($paid->amountCents !== $checkout->amount_cents || $paid->paidAmountCents !== $checkout->amount_cents) {
            return 'O valor pago da cobrança avulsa no gateway não é o do checkout.';
        }

        if ($checkout->gateway_product_id === null || $paid->productIds !== [$checkout->gateway_product_id]) {
            return 'O produto da cobrança avulsa no gateway não é o do checkout.';
        }

        return null;
    }

    // A diferença foi calculada sobre os dias que faltavam do período de quando a cobrança foi aberta:
    // paga depois de a assinatura renovar (o fim do período andou), mudar ou parar, não vale para o que
    // ela é agora. Com outra troca já a caminho do gateway, uma segunda acumularia lá. Com a cobrança da
    // renovação vencida e não processada, a troca pedida agora recusaria a renovação cobrada pelo preço antigo.
    private function stillUpgrades(Clinic $clinic, BillingCheckout $checkout, ?ClinicSubscription $subscription): bool
    {
        return $subscription !== null
            && $subscription->id === $checkout->clinic_subscription_id
            && $subscription->source === SubscriptionSource::Gateway
            && $subscription->status === SubscriptionStatus::Active
            && $subscription->canceled_at === null
            && $subscription->scheduled_plan === null
            && $subscription->gateway_plan_change_price_id === null
            && $subscription->billing_price_id !== $checkout->billing_price_id
            && $checkout->subscription_period_end !== null
            && $subscription->current_period_end?->equalTo($checkout->subscription_period_end) === true
            && ! $this->gatewayPlanChanges->chargeOverdue($subscription, now())
            && $this->access->statusAt($clinic, $subscription, now()) === ClinicAccessStatus::Active;
    }

    // Libera o plano na hora; o gateway passa a cobrar o preço novo a partir da próxima renovação, pela
    // troca pedida depois do commit (que pode falhar sem perder o upgrade nem cobrar de novo).
    private function apply(Clinic $clinic, BillingCheckout $checkout, ClinicSubscription $subscription, GatewaySubscriptionCheckout $paid): void
    {
        $from = $subscription->plan;
        $price = $this->prices->find($checkout->billing_price_id);

        $subscription = $this->entitlements->trackFinancialModuleSince(
            $clinic,
            fn (): ClinicSubscription => $this->subscriptions->update($subscription, [
                'plan' => $checkout->plan,
                'billing_price_id' => $checkout->billing_price_id,
                'amount_cents' => $price->amount_cents,
                'gateway_plan_change_price_id' => $checkout->billing_price_id,
            ]),
        );

        $payment = $this->payments->create([
            'clinic_id' => $clinic->id,
            'clinic_subscription_id' => $subscription->id,
            'billing_checkout_id' => $checkout->id,
            'billing_price_id' => $price->id,
            'gateway_checkout_id' => $checkout->gateway_checkout_id,
            'amount_cents' => $paid->paidAmountCents,
            'receipt_url' => $paid->receiptUrl,
            'paid_at' => now(),
        ]);

        $this->checkouts->markPaid($checkout);
        $this->audit->recordPlanUpgraded($clinic, $subscription, $payment, $from);
        $this->notices->paymentConfirmed($clinic, $payment, $price, PaymentConfirmation::Upgrade, $payment->paid_at, $subscription->current_period_end, $from);

        RequestGatewayPlanChange::dispatch($subscription->id)->afterCommit();
    }
}
