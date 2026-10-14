<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\DTOs\Billing\PaymentReversalResult;
use App\Enums\CancellationOrigin;
use App\Enums\OperatorAlertType;
use App\Enums\PaymentReversal;
use App\Enums\SubscriptionSource;
use App\Exceptions\PaymentReversalException;
use App\Models\BillingPayment;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Repositories\Contracts\BillingAuditRepositoryInterface;
use App\Repositories\Contracts\BillingCheckoutRepositoryInterface;
use App\Repositories\Contracts\BillingPaymentRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\ClinicSubscriptionRepositoryInterface;
use App\Services\Clinic\ClinicAccessService;
use App\Services\Observability\OperatorAlerter;
use App\Support\Cnpj;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class PaymentReversalService
{
    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly ClinicSubscriptionRepositoryInterface $subscriptions,
        private readonly BillingPaymentRepositoryInterface $payments,
        private readonly BillingAuditRepositoryInterface $audit,
        private readonly ClinicAccessService $access,
        private readonly GatewayCancellationService $gatewayCancellations,
        private readonly OperatorAlerter $alerter,
        private readonly BillingCheckoutRepositoryInterface $checkouts,
        private readonly BillingNoticeService $notices,
    ) {}

    // O gateway não reembolsa assinatura pela API: o operador devolve no painel e registra aqui, que
    // cancela a assinatura no gateway e encerra o período pago (a clínica cai em cancelada).
    public function refund(string $document, ?string $gatewayCheckoutId): PaymentReversalResult
    {
        return $this->reverse($document, $gatewayCheckoutId, PaymentReversal::Refund);
    }

    // A contestação tira o dinheiro: a clínica vai direto para somente leitura e perde a fundadora. A
    // assinatura também é cancelada no gateway, porque sem data de ciclo vinda dele a renovação seguinte
    // partiria do fim recuado; regularizar é assinar de novo.
    public function chargeback(string $document, ?string $gatewayCheckoutId): PaymentReversalResult
    {
        return $this->reverse($document, $gatewayCheckoutId, PaymentReversal::Chargeback);
    }

    private function reverse(string $document, ?string $gatewayCheckoutId, PaymentReversal $reversal): PaymentReversalResult
    {
        return DB::transaction(function () use ($document, $gatewayCheckoutId, $reversal): PaymentReversalResult {
            $document = Cnpj::normalize($document);
            $clinic = $this->clinics->findByDocumentForUpdate($document) ?? throw PaymentReversalException::clinicNotFound($document);
            $subscription = $this->subscriptions->currentFor($clinic->id);
            $current = $subscription?->source === SubscriptionSource::Gateway ? $subscription : null;

            if ($gatewayCheckoutId === null && $current === null) {
                throw PaymentReversalException::noGatewaySubscription($clinic);
            }

            $payment = $gatewayCheckoutId === null
                ? $this->payments->latestOfSubscriptionForUpdate($current->id)
                : $this->payments->findOfClinicForUpdate($clinic->id, $gatewayCheckoutId);

            if ($payment === null) {
                throw PaymentReversalException::paymentNotFound($clinic, $gatewayCheckoutId);
            }

            if ($payment->reversal !== null) {
                throw PaymentReversalException::alreadyReversed($payment->gateway_checkout_id);
            }

            $now = CarbonImmutable::now();
            $payment = $this->payments->markReversed($payment, $reversal, $now);

            if ($payment->clinic_subscription_id !== $current?->id) {
                $this->recordOnly($clinic, $payment, 'Estorno registrado de um pagamento que não é da assinatura vigente da clínica: só o pagamento foi marcado; a assinatura vigente, o acesso e o gateway ficaram como estavam. Conferir se cabe outra providência.');

                return new PaymentReversalResult($payment, false);
            }

            if ($this->checkouts->findByGatewayId($payment->gateway_checkout_id)?->purpose->chargesOnce() === true) {
                $this->recordOnly($clinic, $payment, 'Estorno registrado da cobrança avulsa de um upgrade: só o pagamento foi marcado; o plano, o período, o acesso e o gateway ficaram como estavam. Conferir se o upgrade deve ser desfeito à mão.');

                return new PaymentReversalResult($payment, false);
            }

            $from = $clinic->access_status;
            $previousEnd = $current->current_period_end ?? $now;

            $current = match ($reversal) {
                PaymentReversal::Refund => $this->endPaidPeriod($current, $previousEnd, $now),
                PaymentReversal::Chargeback => $this->suspend($clinic, $current, $previousEnd, $now),
            };

            $clinic = $this->access->refreshStatus($this->clinics->find($clinic->id) ?? $clinic, $current);
            $this->audit->recordPaymentReversed($clinic, $from, $current, $payment, $previousEnd);

            match ($reversal) {
                PaymentReversal::Refund => $this->notices->canceled($current, CancellationOrigin::Refund),
                PaymentReversal::Chargeback => $this->notices->chargedBack($current),
            };

            // Dentro da transação: o gateway fora desfaz o registro, e o operador roda de novo.
            $this->gatewayCancellations->cancelIfActive((string) $current->gateway_subscription_id);

            return new PaymentReversalResult($payment, true);
        });
    }

    // Pagamento de uma assinatura que a clínica já substituiu, ou a diferença avulsa de um upgrade: o
    // estorno não diz nada do período que ela paga hoje, então a assinatura vigente e o gateway ficam
    // como estão e o operador decide o resto.
    private function recordOnly(Clinic $clinic, BillingPayment $payment, string $reason): void
    {
        $paidSubscription = $this->subscriptions->find($payment->clinic_subscription_id);

        $this->audit->recordPaymentReversed(
            $clinic,
            $clinic->access_status,
            $paidSubscription,
            $payment,
            $paidSubscription?->current_period_end ?? $payment->paid_at,
        );

        $this->alerter->alert(
            OperatorAlertType::PaymentReversed,
            'reversal:'.$payment->id,
            $reason,
            [
                'clinic_id' => $clinic->id,
                'gateway_checkout_id' => $payment->gateway_checkout_id,
                'reversal' => $payment->reversal?->value,
            ],
        );
    }

    // O cancelamento fica no fim do período encerrado, para a régua ser a da cancelada e não a do atraso.
    private function endPaidPeriod(ClinicSubscription $subscription, CarbonInterface $previousEnd, CarbonInterface $now): ClinicSubscription
    {
        $end = $previousEnd->min($now);

        return $this->subscriptions->update($subscription, [
            'current_period_end' => $end,
            'canceled_at' => $subscription->canceled_at === null ? $end : $subscription->canceled_at->min($end),
        ]);
    }

    // O fim do período recua até a tolerância já ter passado, e o cancelamento vem depois dele: a régua é
    // a do atraso, com somente leitura agora e bloqueio depois dos dias de leitura.
    private function suspend(Clinic $clinic, ClinicSubscription $subscription, CarbonInterface $previousEnd, CarbonInterface $now): ClinicSubscription
    {
        if ($clinic->founder_pricing === true) {
            $clinic = $this->clinics->update($clinic, ['founder_pricing' => false]);
            $this->audit->recordFounderPricingRemoved($clinic, $subscription);
        }

        return $this->subscriptions->update($subscription, [
            'current_period_end' => $previousEnd->min($now->subDays((int) config('billing.grace_days'))),
            'canceled_at' => $subscription->canceled_at ?? $now,
        ]);
    }
}
