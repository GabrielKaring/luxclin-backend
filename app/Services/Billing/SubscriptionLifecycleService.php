<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\DTOs\Billing\GatewaySubscription;
use App\DTOs\Billing\GatewaySubscriptionCheckout;
use App\DTOs\Billing\SyncDecision;
use App\Enums\OperatorAlertType;
use App\Enums\SubscriptionStatus;
use App\Enums\SubscriptionSyncOutcome;
use App\Exceptions\PaymentGatewayUnavailableException;
use App\Jobs\CancelReplacedSubscription;
use App\Models\BillingPrice;
use App\Models\ClinicSubscription;
use App\Repositories\Contracts\BillingAuditRepositoryInterface;
use App\Repositories\Contracts\BillingCheckoutRepositoryInterface;
use App\Repositories\Contracts\BillingPaymentRepositoryInterface;
use App\Repositories\Contracts\BillingPriceRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\ClinicSubscriptionRepositoryInterface;
use App\Services\Billing\Contracts\PaymentGatewayInterface;
use App\Services\Clinic\ClinicAccessService;
use App\Services\Observability\OperatorAlerter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SubscriptionLifecycleService
{
    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly ClinicSubscriptionRepositoryInterface $subscriptions,
        private readonly BillingPaymentRepositoryInterface $payments,
        private readonly BillingCheckoutRepositoryInterface $checkouts,
        private readonly BillingPriceRepositoryInterface $prices,
        private readonly BillingAuditRepositoryInterface $audit,
        private readonly ClinicAccessService $access,
        private readonly PaymentGatewayInterface $gateway,
        private readonly OperatorAlerter $alerter,
    ) {}

    // Cada renovação traz um checkout próprio: o período anda uma vez por checkout pago, a partir do
    // fim anterior, mesmo quando a cobrança só passa numa retentativa.
    public function renew(string $gatewaySubscriptionId, string $gatewayCheckoutId, ?string $gatewayPaymentId): SubscriptionSyncOutcome
    {
        $settled = $this->settledRenewal($gatewayCheckoutId, $gatewayPaymentId);

        if ($settled !== null) {
            return $settled;
        }

        $subscription = $this->subscriptions->findByGatewayId($gatewaySubscriptionId);

        if ($subscription === null) {
            return $this->unknownSubscription($gatewaySubscriptionId, $gatewayCheckoutId);
        }

        if ($this->checkouts->findByGatewayId($gatewayCheckoutId) !== null) {
            return $this->refuse($subscription, $gatewayCheckoutId, 'O evento de renovação aponta um checkout de contratação, não de renovação.');
        }

        $paid = $this->renewalCheckout($subscription, $gatewayCheckoutId);

        if ($paid->pending) {
            throw PaymentGatewayUnavailableException::notConfirmedYet($gatewayCheckoutId);
        }

        if (! $paid->paid) {
            return $this->refuse($subscription, $gatewayCheckoutId, 'O gateway não dá a renovação como paga.');
        }

        $remote = $this->gateway->subscription($gatewaySubscriptionId);
        $refusal = $this->renewalRefusal($subscription, $paid, $remote, $this->expectedPrice($subscription));

        if ($refusal !== null) {
            return $this->refuse($subscription, $gatewayCheckoutId, $refusal.' A renovação foi cobrada no gateway: conferir e estender ou reembolsar à mão.');
        }

        return $this->conclude(
            DB::transaction(fn (): SyncDecision => $this->extend($gatewaySubscriptionId, $paid, $remote, $gatewayPaymentId)),
            $gatewaySubscriptionId,
            $gatewayCheckoutId,
        );
    }

    // A falha não muda nada: a régua corre pelo relógio local a partir do fim do período. A tentativa
    // repetida com id novo só é reconhecida quando o evento a identifica; sem isso, vale o id do evento.
    public function recordPaymentFailure(string $gatewaySubscriptionId, ?int $retryNumber, ?string $installmentId, string $eventId): SubscriptionSyncOutcome
    {
        $subscription = $this->subscriptions->findByGatewayId($gatewaySubscriptionId);

        if ($subscription === null) {
            Log::warning('Falha de cobrança de assinatura que nenhuma clínica tem: nada a registrar.', [
                'gateway_subscription_id' => $gatewaySubscriptionId,
            ]);

            return SubscriptionSyncOutcome::Unmatched;
        }

        return DB::transaction(function () use ($subscription, $gatewaySubscriptionId, $retryNumber, $installmentId, $eventId): SubscriptionSyncOutcome {
            $clinic = $this->clinics->findForUpdate($subscription->clinic_id);

            if ($clinic === null) {
                return SubscriptionSyncOutcome::Unmatched;
            }

            $recorded = $retryNumber === null && $installmentId === null
                ? $this->audit->paymentFailureRecordedForEvent($clinic->id, $eventId)
                : $this->audit->paymentFailureRecorded($clinic->id, $gatewaySubscriptionId, $retryNumber, $installmentId);

            if ($recorded) {
                return SubscriptionSyncOutcome::AlreadyApplied;
            }

            $this->audit->recordPaymentFailed($clinic, $subscription, $retryNumber, $installmentId, $eventId);

            return SubscriptionSyncOutcome::Recorded;
        });
    }

    public function syncCancellation(string $gatewaySubscriptionId, ?string $reportedReason): SubscriptionSyncOutcome
    {
        $subscription = $this->subscriptions->findByGatewayId($gatewaySubscriptionId);

        if ($subscription === null) {
            Log::info('Cancelamento de assinatura que nenhuma clínica tem (como a inesperada que o próprio Luxclin cancelou): nada a fazer.', [
                'gateway_subscription_id' => $gatewaySubscriptionId,
            ]);

            return SubscriptionSyncOutcome::Unmatched;
        }

        if ($subscription->status === SubscriptionStatus::Ended || $subscription->canceled_at !== null) {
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

            if ($subscription->status === SubscriptionStatus::Ended || $subscription->canceled_at !== null) {
                return SubscriptionSyncOutcome::AlreadyApplied;
            }

            $from = $clinic->access_status;
            $subscription = $this->subscriptions->update($subscription, ['canceled_at' => now()]);
            $clinic = $this->access->refreshStatus($clinic, $subscription);
            $this->audit->recordSubscriptionCanceled($clinic, $from, $subscription, $reportedReason);

            return SubscriptionSyncOutcome::Recorded;
        });
    }

    // O checkout da renovação é a chave; o pagamento também, porque o gateway duplica evento com id novo.
    private function settledRenewal(string $gatewayCheckoutId, ?string $gatewayPaymentId): ?SubscriptionSyncOutcome
    {
        $known = $this->payments->findByGatewayCheckoutId($gatewayCheckoutId);

        if ($known !== null) {
            if ($gatewayPaymentId === null || $known->gateway_payment_id === null || $known->gateway_payment_id === $gatewayPaymentId) {
                return SubscriptionSyncOutcome::AlreadyApplied;
            }

            $this->alerter->alert(
                OperatorAlertType::PaymentRejected,
                $gatewayCheckoutId,
                'Renovação que aponta um checkout já pago com outro pagamento: nada foi estendido, conferir no gateway e estender à mão.',
                ['clinic_id' => $known->clinic_id, 'gateway_checkout_id' => $gatewayCheckoutId, 'gateway_payment_id' => $gatewayPaymentId],
            );

            return SubscriptionSyncOutcome::Rejected;
        }

        return $gatewayPaymentId !== null && $this->payments->existsForGatewayPayment($gatewayPaymentId)
            ? SubscriptionSyncOutcome::AlreadyApplied
            : null;
    }

    // O gateway que responde mas não entrega o checkout da renovação (recusa o id ou muda o formato) faria
    // toda renovação voltar com 503 até ele desistir: o operador fica sabendo na primeira vez.
    private function renewalCheckout(ClinicSubscription $subscription, string $gatewayCheckoutId): GatewaySubscriptionCheckout
    {
        try {
            return $this->gateway->subscriptionCheckout($gatewayCheckoutId);
        } catch (PaymentGatewayUnavailableException $e) {
            if ($e->status !== null && $e->status < 500) {
                $this->alerter->alert(
                    OperatorAlertType::SubscriptionDiverged,
                    $gatewayCheckoutId,
                    "O gateway não entregou o checkout da renovação ({$e->getMessage()}): nada foi estendido e o webhook volta com 503 até ele desistir. Conferir a renovação no painel e estender à mão se foi paga.",
                    [
                        'clinic_id' => $subscription->clinic_id,
                        'gateway_subscription_id' => $subscription->gateway_subscription_id,
                        'gateway_checkout_id' => $gatewayCheckoutId,
                    ],
                );
            }

            throw $e;
        }
    }

    private function unknownSubscription(string $gatewaySubscriptionId, string $gatewayCheckoutId): SubscriptionSyncOutcome
    {
        if ($this->gateway->subscription($gatewaySubscriptionId)?->active !== true) {
            Log::warning('Renovação de assinatura desconhecida e sem assinatura ativa no gateway: nada a fazer.', [
                'gateway_subscription_id' => $gatewaySubscriptionId,
                'gateway_checkout_id' => $gatewayCheckoutId,
            ]);

            return SubscriptionSyncOutcome::Unmatched;
        }

        $this->alerter->alert(
            OperatorAlertType::UnmatchedPayment,
            $gatewaySubscriptionId,
            'Renovação de assinatura ativa no gateway que nenhuma clínica tem: conferir, cancelar e reembolsar à mão.',
            ['gateway_subscription_id' => $gatewaySubscriptionId, 'gateway_checkout_id' => $gatewayCheckoutId],
        );

        return SubscriptionSyncOutcome::Unmatched;
    }

    private function refuse(ClinicSubscription $subscription, string $gatewayCheckoutId, string $reason): SubscriptionSyncOutcome
    {
        $this->alerter->alert(OperatorAlertType::PaymentRejected, $gatewayCheckoutId, $reason, [
            'clinic_id' => $subscription->clinic_id,
            'gateway_subscription_id' => $subscription->gateway_subscription_id,
            'gateway_checkout_id' => $gatewayCheckoutId,
        ]);

        return SubscriptionSyncOutcome::Rejected;
    }

    // Com a troca para o fim do período já vencida, a renovação é cobrada pelo plano agendado.
    private function expectedPrice(ClinicSubscription $subscription): ?BillingPrice
    {
        $current = $subscription->billing_price_id === null ? null : $this->prices->find($subscription->billing_price_id);

        if ($subscription->scheduled_plan === null
            || $subscription->scheduled_change_at === null
            || $subscription->current_period_end === null
            || $subscription->scheduled_change_at->greaterThan($subscription->current_period_end)) {
            return $current;
        }

        return $this->prices->activeFor(
            $subscription->scheduled_plan,
            $subscription->scheduled_interval ?? $subscription->interval,
            $current?->founder === true,
        );
    }

    private function renewalRefusal(ClinicSubscription $subscription, GatewaySubscriptionCheckout $paid, ?GatewaySubscription $remote, ?BillingPrice $price): ?string
    {
        if ($remote === null) {
            return 'A assinatura do evento não existe no gateway.';
        }

        if ($remote->customerId !== $subscription->gateway_customer_id || $paid->customerId !== $subscription->gateway_customer_id) {
            return 'O cliente da renovação no gateway não é o da assinatura.';
        }

        if ($price === null || $paid->amountCents !== $price->amount_cents || $paid->paidAmountCents !== $price->amount_cents) {
            return 'O valor da renovação no gateway não é o esperado.';
        }

        if ($price->gateway_product_id === null || $paid->productIds !== [$price->gateway_product_id]) {
            return 'O produto da renovação no gateway não é o esperado.';
        }

        return null;
    }

    private function extend(string $gatewaySubscriptionId, GatewaySubscriptionCheckout $paid, GatewaySubscription $remote, ?string $gatewayPaymentId): SyncDecision
    {
        $subscription = $this->subscriptions->findByGatewayId($gatewaySubscriptionId);
        $clinic = $subscription === null ? null : $this->clinics->findForUpdate($subscription->clinic_id);
        $subscription = $this->subscriptions->findByGatewayIdForUpdate($gatewaySubscriptionId);

        if ($clinic === null || $subscription === null) {
            return new SyncDecision(SubscriptionSyncOutcome::Unmatched);
        }

        if ($this->payments->findByGatewayCheckoutId($paid->id) !== null
            || ($gatewayPaymentId !== null && $this->payments->existsForGatewayPayment($gatewayPaymentId))) {
            return new SyncDecision(SubscriptionSyncOutcome::AlreadyApplied, $clinic->id);
        }

        if ($subscription->status === SubscriptionStatus::Ended) {
            return new SyncDecision(
                SubscriptionSyncOutcome::Unmatched,
                $clinic->id,
                OperatorAlertType::UnexpectedRenewal,
                'Renovação cobrada de uma assinatura que a clínica já substituiu: nada foi estendido, cancelamento pedido ao gateway, conferir o reembolso manual.',
                replaced: [$gatewaySubscriptionId],
            );
        }

        $from = $clinic->access_status;
        $previousEnd = $subscription->current_period_end ?? now();

        $subscription = $this->subscriptions->update($subscription, [
            'current_period_start' => $previousEnd,
            'current_period_end' => $subscription->interval->after($previousEnd),
        ]);

        $payment = $this->payments->create([
            'clinic_id' => $clinic->id,
            'clinic_subscription_id' => $subscription->id,
            'gateway_checkout_id' => $paid->id,
            'gateway_payment_id' => $gatewayPaymentId,
            'amount_cents' => $paid->paidAmountCents,
            'method' => $remote->method,
            'receipt_url' => $paid->receiptUrl,
            'paid_at' => now(),
        ]);

        $clinic = $this->access->refreshStatus($clinic, $subscription);
        $this->audit->recordSubscriptionRenewed($clinic, $from, $subscription, $payment, $previousEnd);

        // Cobrada depois do cancelamento: foi paga, então vale; quem decide o reembolso é o operador.
        return new SyncDecision(
            SubscriptionSyncOutcome::Renewed,
            $clinic->id,
            $subscription->canceled_at === null ? null : OperatorAlertType::UnexpectedRenewal,
            'Renovação cobrada depois do cancelamento da assinatura: o período pago foi estendido, conferir com a clínica se mantém ou reembolsa.',
        );
    }

    private function conclude(SyncDecision $decision, string $gatewaySubscriptionId, string $gatewayCheckoutId): SubscriptionSyncOutcome
    {
        foreach ($decision->replaced as $subscriptionId) {
            CancelReplacedSubscription::dispatch($subscriptionId)->afterCommit();
        }

        if ($decision->alert !== null) {
            $this->alerter->alert($decision->alert, $gatewayCheckoutId, $decision->reason ?? $decision->alert->title(), [
                'clinic_id' => $decision->clinicId,
                'gateway_subscription_id' => $gatewaySubscriptionId,
                'gateway_checkout_id' => $gatewayCheckoutId,
            ]);
        }

        return $decision->outcome;
    }
}
