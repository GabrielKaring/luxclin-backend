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
use App\Enums\PlanCode;
use App\Enums\SubscriptionSource;
use App\Enums\SubscriptionStatus;
use App\Enums\SubscriptionSyncOutcome;
use App\Exceptions\PaymentGatewayUnavailableException;
use App\Jobs\CancelReplacedSubscription;
use App\Jobs\CancelUnexpectedSubscription;
use App\Models\BillingCheckout;
use App\Models\BillingPrice;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Repositories\Contracts\BillingAuditRepositoryInterface;
use App\Repositories\Contracts\BillingCheckoutRepositoryInterface;
use App\Repositories\Contracts\BillingPaymentRepositoryInterface;
use App\Repositories\Contracts\BillingPriceRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\ClinicSubscriptionRepositoryInterface;
use App\Services\Billing\Contracts\PaymentGatewayInterface;
use App\Services\Clinic\ClinicAccessService;
use App\Services\Clinic\ClinicTrialService;
use App\Services\Observability\OperatorAlerter;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SubscriptionSynchronizer
{
    private const SECOND_SUBSCRIPTION = 'Segunda assinatura gerada pelo mesmo checkout: cancelamento pedido ao gateway, conferir o reembolso manual.';

    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly BillingCheckoutRepositoryInterface $checkouts,
        private readonly BillingPriceRepositoryInterface $prices,
        private readonly ClinicSubscriptionRepositoryInterface $subscriptions,
        private readonly BillingPaymentRepositoryInterface $payments,
        private readonly BillingAuditRepositoryInterface $audit,
        private readonly ClinicTrialService $trials,
        private readonly ClinicAccessService $access,
        private readonly EntitlementService $entitlements,
        private readonly PaymentGatewayInterface $gateway,
        private readonly OperatorAlerter $alerter,
        private readonly UpgradeChargeService $upgradeCharges,
        private readonly GatewayCancellationService $gatewayCancellations,
    ) {}

    // O evento só aponta o checkout: nada é ativado pelo que ele diz, e sim pelo que o gateway confirma.
    // O efeito vale uma vez por checkout, decidido com a clínica e o checkout relidos com lock.
    public function sync(string $gatewayCheckoutId, SyncHint $hint = new SyncHint): SubscriptionSyncOutcome
    {
        $checkout = $this->checkouts->findByGatewayId($gatewayCheckoutId);

        if ($checkout === null) {
            return $this->unknownCheckout($gatewayCheckoutId);
        }

        $settled = $this->settledOutcome($checkout, $hint);

        if ($settled !== null) {
            return $settled;
        }

        $chargesOnce = $checkout->purpose->chargesOnce();
        $paid = $chargesOnce
            ? $this->gateway->oneTimeCheckout($gatewayCheckoutId)
            : $this->gateway->subscriptionCheckout($gatewayCheckoutId);

        if ($paid->pending) {
            throw PaymentGatewayUnavailableException::notConfirmedYet($gatewayCheckoutId);
        }

        if (! $paid->paid) {
            return $this->conclude(DB::transaction(fn (): SyncDecision => $this->refuseUnpaid($gatewayCheckoutId)), $gatewayCheckoutId);
        }

        if ($chargesOnce) {
            return $this->conclude(
                DB::transaction(fn (): SyncDecision => $this->upgradeCharges->decide($gatewayCheckoutId, $checkout->clinic_id, $paid)),
                $gatewayCheckoutId,
            );
        }

        $subscriptions = $this->gateway->subscriptionsOfCheckout($gatewayCheckoutId);

        if ($subscriptions === []) {
            throw PaymentGatewayUnavailableException::paidWithoutSubscription($gatewayCheckoutId);
        }

        $price = $this->prices->find($checkout->billing_price_id);

        $decision = DB::transaction(
            fn (): SyncDecision => $this->decide($gatewayCheckoutId, $checkout->clinic_id, $paid, $subscriptions, $price, $hint),
        );

        return $this->conclude($decision, $gatewayCheckoutId);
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

    // O evento repetido do mesmo checkout (o gateway manda mais de um) não consulta o gateway de novo.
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

        // Quem ativou pode ter sido o checkout.completed, que não traz o pagamento.
        if ($hint->paymentId !== null) {
            $this->payments->attachGatewayPaymentId($checkout->gateway_checkout_id, $hint->paymentId);
        }

        return SubscriptionSyncOutcome::AlreadyApplied;
    }

    private function unknownCheckout(string $gatewayCheckoutId): SubscriptionSyncOutcome
    {
        $active = $this->activeIds($this->gateway->subscriptionsOfCheckout($gatewayCheckoutId));

        if ($active === []) {
            Log::warning('Webhook de pagamento para checkout desconhecido, sem assinatura ativa no gateway: nada a fazer.', [
                'gateway_checkout_id' => $gatewayCheckoutId,
            ]);

            return SubscriptionSyncOutcome::Unmatched;
        }

        return $this->conclude(new SyncDecision(
            SubscriptionSyncOutcome::Unmatched,
            alert: OperatorAlertType::UnmatchedPayment,
            reason: 'Assinatura paga no gateway sem checkout correspondente: cancelamento pedido ao gateway, conferir o reembolso manual.',
            cancel: $active,
        ), $gatewayCheckoutId);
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

    private function decide(string $gatewayCheckoutId, string $clinicId, GatewaySubscriptionCheckout $paid, array $subscriptions, ?BillingPrice $price, SyncHint $hint): SyncDecision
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

    // Fica a assinatura que a ativação gravou, não a mais antiga da lista: com o cache do gateway, a
    // ativação pode ter visto só a mais nova.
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

        // A recusa é suspeita: quem cancela e reembolsa é o operador, não o webhook.
        if ($refusal !== null) {
            $charging = $this->activeIds($subscriptions);

            return $this->reject($checkout, $refusal.($charging === []
                ? ' O checkout foi pago: conferir e reembolsar à mão.'
                : ' A assinatura continua ativa e cobrando no gateway: cancelar e reembolsar à mão.'), $charging);
        }

        $current = $this->subscriptions->currentFor($clinic->id);
        $replaced = [];

        // A assinatura viva no gateway continua cobrando: uma segunda cobraria em dobro, salvo a que
        // regulariza o atraso ou troca a mensal pela anual, que a substitui e a cancela depois de paga.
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

        $this->activate($clinic, $checkout, $paid, $kept, $current, $price, $hint->paymentOf($kept->id));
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

    // O pago recusado sai de pendente: o owner não vê mais como aberto um link que já foi pago.
    private function reject(BillingCheckout $checkout, string $reason, array $charging = []): SyncDecision
    {
        $this->checkouts->markRejected($checkout);

        return new SyncDecision(SubscriptionSyncOutcome::Rejected, $checkout->clinic_id, OperatorAlertType::PaymentRejected, $reason, charging: $charging);
    }

    private function refusalOf(BillingCheckout $checkout, GatewaySubscriptionCheckout $paid, GatewaySubscription $kept, ?BillingPrice $price): ?string
    {
        if ($paid->customerId !== $checkout->gateway_customer_id || $kept->customerId !== $checkout->gateway_customer_id) {
            return 'O cliente do pagamento no gateway não é o do checkout.';
        }

        if ($paid->amountCents !== $checkout->amount_cents
            || $paid->paidAmountCents !== $checkout->amount_cents
            || $kept->amountCents !== $checkout->amount_cents) {
            return 'O valor pago no gateway não é o do checkout.';
        }

        if ($price?->gateway_product_id === null || $paid->productIds !== [$price->gateway_product_id]) {
            return 'O produto pago no gateway não é o do checkout.';
        }

        if (! $kept->active) {
            return 'A assinatura gerada pelo checkout não está ativa no gateway.';
        }

        return null;
    }

    private function activate(Clinic $clinic, BillingCheckout $checkout, GatewaySubscriptionCheckout $paid, GatewaySubscription $kept, ?ClinicSubscription $current, BillingPrice $price, ?string $gatewayPaymentId): void
    {
        $from = $clinic->access_status;
        $start = $kept->createdAt->min(CarbonImmutable::now());
        $credited = $this->creditedSeconds($clinic, $current, $checkout, $price, $start);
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
            'gateway_checkout_id' => $checkout->gateway_checkout_id,
            'gateway_payment_id' => $gatewayPaymentId,
            'amount_cents' => $paid->paidAmountCents,
            'method' => $kept->method,
            'receipt_url' => $paid->receiptUrl,
            'paid_at' => $start,
        ]);

        // O índice de um pendente por clínica garante que o pago era o único pendente: nada mais a descartar.
        $this->checkouts->markPaid($checkout);
        $this->audit->recordSubscriptionActivated($clinic, $from, $subscription, $payment, $credited);
    }

    // Pagou durante o teste: os dias que faltavam dele vão para o fim do período. Reassinou com a
    // cancelada ainda paga, ou trocou a mensal pela anual: os dias pagos que faltavam também. O gateway
    // ancora a anual no pagamento, então o fim local fica esses dias à frente da cobrança dele, sempre os
    // mesmos, porque a renovação estende a partir do fim local.
    private function creditedSeconds(Clinic $clinic, ?ClinicSubscription $current, BillingCheckout $checkout, BillingPrice $price, CarbonInterface $start): int
    {
        if ($this->trials->isTrialRunning($clinic, $start)) {
            return (int) $start->diffInSeconds($clinic->trial_ends_at);
        }

        if ($current?->source !== SubscriptionSource::Gateway || $current->current_period_end?->greaterThan($start) !== true) {
            return 0;
        }

        $converts = in_array($checkout->purpose, [CheckoutPurpose::IntervalSwitch, CheckoutPurpose::Reactivation], true);
        $credited = 0;

        foreach ($this->paidStretches($current, $price, $start) as [$seconds, $plan, $paidCents]) {
            $credited += $converts && $plan !== $checkout->plan
                ? $this->valuedInPlan($seconds, $current, $paidCents, $price)
                : $seconds;
        }

        return $credited;
    }

    // Com o plano menor já cobrado à espera do fim do período, os dias até esse fim foram pagos no plano
    // maior, pelo último pagamento de período nele (a assinatura já guarda o preço do menor; sem esse
    // pagamento, o preço do catálogo); os seguintes, no menor.
    private function paidStretches(ClinicSubscription $current, BillingPrice $price, CarbonInterface $start): array
    {
        $end = $current->current_period_end;
        $changeAt = $current->scheduled_change_at;

        if (! $this->entitlements->awaitsPeriodEnd($current) || $changeAt === null || $changeAt->lessThanOrEqualTo($start)) {
            return [[(int) $start->diffInSeconds($end), $this->entitlements->planAt($current, $start), $current->amount_cents]];
        }

        $changeAt = $changeAt->min($end);

        return [
            [(int) $start->diffInSeconds($changeAt), $current->plan, $this->paidCentsInPlan($current, $price)],
            [(int) $changeAt->diffInSeconds($end), $current->scheduled_plan, $current->amount_cents],
        ];
    }

    // Em outro plano, os dias pagos no anterior valem os dias do plano novo que o mesmo dinheiro compra,
    // na proporção dos preços dos dois no ciclo da assinatura anterior: reassinar num plano maior não sai
    // como upgrade sem a diferença. Sem esse preço do plano novo no catálogo, valem os mesmos dias.
    private function valuedInPlan(int $seconds, ClinicSubscription $current, ?int $paidCents, BillingPrice $price): int
    {
        $targetCents = $this->sameCycleCents($price->plan, $current, $price);

        if ($targetCents === null || $paidCents === null || $targetCents === 0) {
            return $seconds;
        }

        return intdiv($seconds * $paidCents, $targetCents);
    }

    private function paidCentsInPlan(ClinicSubscription $current, BillingPrice $price): ?int
    {
        $paid = $current->interval === null ? null : $this->payments->latestPeriodAmountInPlan($current->id, $current->plan, $current->interval);

        return $paid ?? $this->sameCycleCents($current->plan, $current, $price);
    }

    private function sameCycleCents(PlanCode $plan, ClinicSubscription $current, BillingPrice $price): ?int
    {
        return $current->interval === null ? null : $this->prices->activeFor($plan, $current->interval, $price->founder)?->amount_cents;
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
