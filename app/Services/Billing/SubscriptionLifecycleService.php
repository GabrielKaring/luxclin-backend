<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\DTOs\Billing\GatewaySubscription;
use App\DTOs\Billing\GatewaySubscriptionCheckout;
use App\DTOs\Billing\SyncDecision;
use App\Enums\OperatorAlertType;
use App\Enums\PaymentConfirmation;
use App\Enums\SubscriptionSource;
use App\Enums\SubscriptionStatus;
use App\Enums\SubscriptionSyncOutcome;
use App\Exceptions\PaymentGatewayUnavailableException;
use App\Jobs\CancelReplacedSubscription;
use App\Models\BillingPrice;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Repositories\Contracts\BillingAuditRepositoryInterface;
use App\Repositories\Contracts\BillingCheckoutRepositoryInterface;
use App\Repositories\Contracts\BillingPaymentRepositoryInterface;
use App\Repositories\Contracts\BillingPriceRepositoryInterface;
use App\Repositories\Contracts\BillingRefusedRenewalRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\ClinicSubscriptionRepositoryInterface;
use App\Services\Billing\Contracts\PaymentGatewayInterface;
use App\Services\Clinic\ClinicAccessService;
use App\Services\Observability\OperatorAlerter;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SubscriptionLifecycleService
{
    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly ClinicSubscriptionRepositoryInterface $subscriptions,
        private readonly BillingPaymentRepositoryInterface $payments,
        private readonly BillingRefusedRenewalRepositoryInterface $refusedRenewals,
        private readonly BillingCheckoutRepositoryInterface $checkouts,
        private readonly BillingPriceRepositoryInterface $prices,
        private readonly BillingAuditRepositoryInterface $audit,
        private readonly ClinicAccessService $access,
        private readonly PaymentGatewayInterface $gateway,
        private readonly OperatorAlerter $alerter,
        private readonly EntitlementService $entitlements,
        private readonly GatewayPlanChangeService $gatewayPlanChanges,
        private readonly ScheduledPlanChangeService $scheduledChanges,
        private readonly BillingNoticeService $notices,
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
        $price = $this->expectedPrice($subscription);
        $refusal = $this->renewalRefusal($subscription, $paid, $remote, $price);

        // Cobrada no gateway, a recusada conta como cobrança feita: o gateway segue para a do ciclo seguinte.
        if ($refusal !== null) {
            $this->refusedRenewals->record($subscription->clinic_id, $subscription->id, $gatewayCheckoutId);

            return $this->refuse($subscription, $gatewayCheckoutId, $refusal.' A renovação foi cobrada no gateway e o período local não foi estendido: sem ação do operador (estender o período à mão ou reembolsar a cobrança), a clínica entra na régua de inadimplência no fim do período. A próxima cobrança do gateway já conta esta como feita.');
        }

        return $this->conclude(
            DB::transaction(fn (): SyncDecision => $this->extend($gatewaySubscriptionId, $paid, $remote, $price, $gatewayPaymentId)),
            $gatewaySubscriptionId,
            $gatewayCheckoutId,
        );
    }

    // A falha não muda nada: a régua corre pelo relógio local a partir do fim do período. A tentativa
    // repetida com id novo só é reconhecida quando o evento a identifica; sem isso, vale o id do evento.
    // Como os outros eventos, só tem efeito (trilha e aviso) depois de o gateway confirmar a assinatura.
    public function recordPaymentFailure(string $gatewaySubscriptionId, ?int $retryNumber, ?string $installmentId, string $eventId): SubscriptionSyncOutcome
    {
        $subscription = $this->subscriptions->findByGatewayId($gatewaySubscriptionId);

        if ($subscription === null) {
            Log::warning('Falha de cobrança de assinatura que nenhuma clínica tem: nada a registrar.', [
                'gateway_subscription_id' => $gatewaySubscriptionId,
            ]);

            return SubscriptionSyncOutcome::Unmatched;
        }

        if ($this->paymentFailureRecorded($subscription, $gatewaySubscriptionId, $retryNumber, $installmentId, $eventId)) {
            return SubscriptionSyncOutcome::AlreadyApplied;
        }

        if (! $this->isCurrentGatewaySubscription($subscription)) {
            return $this->ignoreFailureOfReplaced($subscription);
        }

        if (! $this->gatewayConfirmsSubscription($subscription)) {
            return SubscriptionSyncOutcome::Rejected;
        }

        return DB::transaction(fn (): SubscriptionSyncOutcome => $this->recordConfirmedPaymentFailure(
            $subscription,
            $gatewaySubscriptionId,
            $retryNumber,
            $installmentId,
            $eventId,
        ));
    }

    private function recordConfirmedPaymentFailure(ClinicSubscription $confirmed, string $gatewaySubscriptionId, ?int $retryNumber, ?string $installmentId, string $eventId): SubscriptionSyncOutcome
    {
        $clinic = $this->clinics->findForUpdate($confirmed->clinic_id);
        $subscription = $this->subscriptions->find($confirmed->id);

        if ($clinic === null || $subscription === null) {
            return SubscriptionSyncOutcome::Unmatched;
        }

        if ($this->paymentFailureRecorded($subscription, $gatewaySubscriptionId, $retryNumber, $installmentId, $eventId)) {
            return SubscriptionSyncOutcome::AlreadyApplied;
        }

        if (! $this->isCurrentGatewaySubscription($subscription)) {
            return $this->ignoreFailureOfReplaced($subscription);
        }

        $this->audit->recordPaymentFailed($clinic, $subscription, $retryNumber, $installmentId, $eventId);
        $this->notices->paymentFailed($subscription);

        return SubscriptionSyncOutcome::Recorded;
    }

    private function isCurrentGatewaySubscription(ClinicSubscription $subscription): bool
    {
        return $subscription->status === SubscriptionStatus::Active && $subscription->source === SubscriptionSource::Gateway;
    }

    private function ignoreFailureOfReplaced(ClinicSubscription $subscription): SubscriptionSyncOutcome
    {
        Log::info('Falha de cobrança de assinatura que não é mais a vigente da clínica: nada a registrar.', [
            'clinic_id' => $subscription->clinic_id,
            'gateway_subscription_id' => $subscription->gateway_subscription_id,
        ]);

        return SubscriptionSyncOutcome::Unmatched;
    }

    private function gatewayConfirmsSubscription(ClinicSubscription $subscription): bool
    {
        $gatewaySubscriptionId = (string) $subscription->gateway_subscription_id;
        $refusal = $this->paymentFailureRefusal($subscription, $this->gateway->subscription($gatewaySubscriptionId));

        if ($refusal === null) {
            return true;
        }

        $this->alerter->alert(
            OperatorAlertType::SubscriptionDiverged,
            $gatewaySubscriptionId,
            $refusal.' A falha de cobrança não foi registrada nem avisada: conferir no gateway.',
            ['clinic_id' => $subscription->clinic_id, 'gateway_subscription_id' => $gatewaySubscriptionId],
        );

        return false;
    }

    private function paymentFailureRecorded(ClinicSubscription $subscription, string $gatewaySubscriptionId, ?int $retryNumber, ?string $installmentId, string $eventId): bool
    {
        return $retryNumber === null && $installmentId === null
            ? $this->audit->paymentFailureRecordedForEvent($subscription->clinic_id, $eventId)
            : $this->audit->paymentFailureRecorded($subscription->clinic_id, $gatewaySubscriptionId, $retryNumber, $installmentId);
    }

    private function paymentFailureRefusal(ClinicSubscription $subscription, ?GatewaySubscription $remote): ?string
    {
        if ($remote === null) {
            return 'A assinatura da falha de cobrança não existe no gateway.';
        }

        if ($remote->customerId !== $subscription->gateway_customer_id) {
            return 'A assinatura da falha de cobrança é de outro cliente no gateway.';
        }

        if ($subscription->gateway_plan_change_price_id === null && $remote->amountCents !== $subscription->amount_cents) {
            return "A assinatura da falha de cobrança cobra {$remote->amountCents} centavos no gateway e a da clínica é de {$subscription->amount_cents}.";
        }

        return null;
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

    // A renovação é cobrada pelo produto que está no gateway: o da troca registrada lá (o preço de quando
    // foi pedida, não o que o catálogo vende hoje) ou, sem troca registrada, o da assinatura. A troca
    // agendada que ainda não foi pedida não muda o preço da cobrança.
    private function expectedPrice(ClinicSubscription $subscription): ?BillingPrice
    {
        $priceId = $subscription->gateway_plan_change_id === null
            ? $subscription->billing_price_id
            : $subscription->gateway_plan_change_price_id;

        return $priceId === null ? null : $this->prices->find($priceId);
    }

    // A troca agendada só é pedida ao gateway na véspera da cobrança pendente: registrada lá, a renovação
    // aceita é a dessa cobrança e veio pelo preço novo.
    private function scheduledChangeDue(ClinicSubscription $subscription): bool
    {
        return $subscription->scheduled_plan !== null && $subscription->gateway_plan_change_id !== null;
    }

    // A troca registrada no gateway, se havia, entrou nesta cobrança. O upgrade passa a valer aqui; o
    // downgrade só muda o preço, porque o período que já estava pago no plano maior vai até o fim
    // anterior. A agendada que não chegou ao gateway a tempo fica para depois, com o preço dela guardado.
    private function renewedPlan(ClinicSubscription $subscription, BillingPrice $price, bool $appliesScheduled, bool $chargesDowngrade, ?CarbonInterface $postponedTo, CarbonInterface $previousEnd): array
    {
        if ($chargesDowngrade) {
            return [
                'billing_price_id' => $price->id,
                'amount_cents' => $price->amount_cents,
                'scheduled_change_at' => $previousEnd,
                'gateway_plan_change_price_id' => null,
                'gateway_plan_change_id' => null,
            ];
        }

        if ($appliesScheduled) {
            return [
                'plan' => $price->plan,
                'interval' => $price->interval,
                'billing_price_id' => $price->id,
                'amount_cents' => $price->amount_cents,
                'scheduled_plan' => null,
                'scheduled_interval' => null,
                'scheduled_change_at' => null,
                'gateway_plan_change_price_id' => null,
                'gateway_plan_change_id' => null,
            ];
        }

        if ($subscription->scheduled_plan !== null) {
            return $postponedTo === null ? [] : ['scheduled_change_at' => $postponedTo];
        }

        return ['gateway_plan_change_price_id' => null, 'gateway_plan_change_id' => null];
    }

    // O upgrade passa para a cobrança seguinte do gateway e o downgrade, para o fim do período que esta
    // renovação pagou no plano atual. Já marcada para depois disso (a reconciliação que recupera uma
    // renovação antiga), a troca fica onde está.
    private function postponedChangeAt(ClinicSubscription $subscription, ?CarbonInterface $nextCharge, CarbonInterface $end): ?CarbonInterface
    {
        $changeAt = $this->scheduledChanges->downgrades($subscription, $subscription->scheduled_plan) ? $end : ($nextCharge ?? $end);

        return $subscription->scheduled_change_at?->greaterThanOrEqualTo($changeAt) === true ? null : $changeAt;
    }

    // O alerta usa o tipo e o alvo do pedido que falhou: a falha já alertada na janela dele não sai de novo.
    private function postponeScheduledChange(Clinic $clinic, ClinicSubscription $subscription, ?CarbonInterface $previousChangeAt): void
    {
        $this->audit->recordScheduledPlanChangePostponed($clinic, $subscription, $previousChangeAt);

        DB::afterCommit(fn (): bool => $this->alerter->alert(
            OperatorAlertType::GatewayPlanChangeFailed,
            $subscription->id,
            'A troca de plano agendada não estava registrada no gateway quando a renovação foi cobrada: a renovação veio pelo plano anterior e foi aceita, e a troca passou para depois (o upgrade para a cobrança seguinte, o downgrade para o fim do período que esta renovação pagou). A reconciliação diária pede o registro na véspera da cobrança seguinte; conferir se ela está rodando e se o pedido ao gateway passa.',
            [
                'clinic_id' => $clinic->id,
                'gateway_subscription_id' => $subscription->gateway_subscription_id,
                'previous_effective_at' => $previousChangeAt?->toISOString(),
                'effective_at' => $subscription->scheduled_change_at?->toISOString(),
            ],
        ));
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

    private function extend(string $gatewaySubscriptionId, GatewaySubscriptionCheckout $paid, GatewaySubscription $remote, BillingPrice $price, ?string $gatewayPaymentId): SyncDecision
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
        // O plano menor já cobrado e vencido que a rotina ainda não gravou vale antes de o período andar de novo.
        $subscription = $this->scheduledChanges->applyIfDue($clinic, $subscription, now()) ?? $subscription;
        $previousEnd = $subscription->current_period_end ?? now();
        $previousPlan = $subscription->plan;
        $previousChangeAt = $subscription->scheduled_change_at;
        $appliesScheduled = $this->scheduledChangeDue($subscription);
        $chargesDowngrade = $appliesScheduled && $this->scheduledChanges->downgrades($subscription, $subscription->scheduled_plan);
        $end = $price->interval->after($previousEnd);

        $payment = $this->payments->create([
            'clinic_id' => $clinic->id,
            'clinic_subscription_id' => $subscription->id,
            'billing_price_id' => $price->id,
            'gateway_checkout_id' => $paid->id,
            'gateway_payment_id' => $gatewayPaymentId,
            'amount_cents' => $paid->paidAmountCents,
            'method' => $remote->method,
            'receipt_url' => $paid->receiptUrl,
            'paid_at' => now(),
        ]);

        // Já cobrado, o plano menor ainda à frente (dias creditados além de uma cobrança) fica onde está: a
        // renovação só estende o período, pelo preço dele.
        $postponedTo = $appliesScheduled || $subscription->scheduled_plan === null || $this->entitlements->awaitsPeriodEnd($subscription)
            ? null
            : $this->postponedChangeAt($subscription, $this->gatewayPlanChanges->nextChargeAt($subscription, now()), $end);
        $renewed = $this->renewedPlan($subscription, $price, $appliesScheduled, $chargesDowngrade, $postponedTo, $previousEnd);

        $subscription = $this->entitlements->trackFinancialModuleSince($clinic, fn (): ClinicSubscription => $this->subscriptions->update($subscription, [
            'current_period_start' => $previousEnd,
            'current_period_end' => $end,
            ...$renewed,
        ]));

        if ($appliesScheduled && ! $chargesDowngrade) {
            $this->audit->recordScheduledPlanChangeApplied($clinic, $subscription, $previousPlan);
        }

        if ($postponedTo !== null) {
            $this->postponeScheduledChange($clinic, $subscription, $previousChangeAt);
        }

        // Renovação que chega depois do fim anterior (paga numa retentativa): o plano menor já vale.
        $subscription = $this->scheduledChanges->applyIfDue($clinic, $subscription, now()) ?? $subscription;

        $clinic = $this->access->refreshStatus($clinic, $subscription);
        $this->audit->recordSubscriptionRenewed($clinic, $from, $subscription, $payment, $previousEnd);
        $upgradedAtRenewal = $appliesScheduled && ! $chargesDowngrade;
        $this->notices->paymentConfirmed(
            $clinic,
            $payment,
            $price,
            $upgradedAtRenewal ? PaymentConfirmation::RenewalWithNewPlan : PaymentConfirmation::Renewal,
            $previousEnd,
            $end,
            $upgradedAtRenewal ? $previousPlan : null,
        );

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
