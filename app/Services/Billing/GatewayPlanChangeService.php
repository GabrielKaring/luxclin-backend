<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Enums\OperatorAlertType;
use App\Enums\SubscriptionStatus;
use App\Exceptions\PaymentGatewayUnavailableException;
use App\Models\ClinicSubscription;
use App\Repositories\Contracts\BillingAuditRepositoryInterface;
use App\Repositories\Contracts\BillingPaymentRepositoryInterface;
use App\Repositories\Contracts\BillingPriceRepositoryInterface;
use App\Repositories\Contracts\BillingRefusedRenewalRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\ClinicSubscriptionRepositoryInterface;
use App\Services\Billing\Contracts\PaymentGatewayInterface;
use App\Services\Observability\OperatorAlerter;
use App\Services\Observability\PiiScrubber;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Throwable;

class GatewayPlanChangeService
{
    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly ClinicSubscriptionRepositoryInterface $subscriptions,
        private readonly BillingPriceRepositoryInterface $prices,
        private readonly BillingPaymentRepositoryInterface $payments,
        private readonly BillingRefusedRenewalRepositoryInterface $refusedRenewals,
        private readonly BillingAuditRepositoryInterface $audit,
        private readonly PaymentGatewayInterface $gateway,
        private readonly OperatorAlerter $alerter,
    ) {}

    // O gateway acumula as trocas pendentes e não mostra nenhuma na leitura da assinatura: o id da troca
    // pedida fica guardado, e com ele gravado nenhuma outra é pedida.
    public function request(string $clinicSubscriptionId): void
    {
        DB::transaction(function () use ($clinicSubscriptionId): void {
            $subscription = $this->subscriptions->findForUpdate($clinicSubscriptionId);

            if ($subscription === null
                || $subscription->status !== SubscriptionStatus::Active
                || $subscription->canceled_at !== null
                || $subscription->gateway_plan_change_price_id === null
                || $subscription->gateway_plan_change_id !== null
                || ! $this->dueAtGateway($subscription, now())) {
                return;
            }

            $price = $this->prices->find($subscription->gateway_plan_change_price_id);
            $productId = $price->gateway_product_id ?? throw PaymentGatewayUnavailableException::productNotSynced($price->external_id);

            $subscription = $this->subscriptions->update($subscription, [
                'gateway_plan_change_id' => $this->gateway->changeSubscriptionPlan((string) $subscription->gateway_subscription_id, $productId),
            ]);

            $clinic = $this->clinics->find($subscription->clinic_id);

            if ($clinic !== null) {
                $this->audit->recordGatewayPlanChangeRequested($clinic, $subscription, $price);
            }
        });
    }

    // A cobrança do gateway ancora na criação da assinatura lá e não no fim local, que fica à frente dele
    // pelos dias creditados. Cada cobrança sai da anterior, como a renovação local, e a pendente é a que
    // segue as já cobradas (renovação aceita ou recusada): a que o gateway ainda retenta continua sendo a
    // próxima, mesmo vencida. Passadas as retentativas sem aviso dela, o gateway já a encerrou; o prazo
    // ganha mais um intervalo de retentativa, porque a última cai no limite e o aviso dela pode atrasar.
    public function nextChargeAt(ClinicSubscription $subscription, CarbonInterface $now): ?CarbonInterface
    {
        $charge = $subscription->gateway_anchored_at;

        if ($charge === null || $subscription->interval === null) {
            return null;
        }

        $charged = $this->payments->countRenewalsOfSubscription($subscription->id)
            + $this->refusedRenewals->countUnpaidOfSubscription($subscription->id);
        $retriesEndedBefore = $now->copy()->subDays($this->retryWindowDays());
        $charge = $subscription->interval->after($charge);

        for ($skipped = 0; $skipped < $charged || $charge->lessThan($retriesEndedBefore); $skipped++) {
            $charge = $subscription->interval->after($charge);
        }

        return $charge;
    }

    // Da cobrança até o gateway desistir dela, com a folga de um intervalo para o aviso da última retentativa.
    public function retryWindowDays(): int
    {
        return ((int) config('billing.checkout.retry_attempts') + 1) * (int) config('billing.checkout.retry_every_days');
    }

    public function chargeOverdue(ClinicSubscription $subscription, CarbonInterface $now): bool
    {
        return $this->nextChargeAt($subscription, $now)?->lessThanOrEqualTo($now) === true;
    }

    // O upgrade pago vai ao gateway na hora. A troca agendada fica desfazível até a véspera da cobrança e
    // não é pedida com ela vencida, porque a retentativa sai pelo preço antigo; sem a data da cobrança,
    // vai na hora, que é perder o desfazer e não a cobrança certa.
    private function dueAtGateway(ClinicSubscription $subscription, CarbonInterface $now): bool
    {
        if ($subscription->scheduled_plan === null) {
            return true;
        }

        $charge = $this->nextChargeAt($subscription, $now);

        return $charge === null
            || ($charge->greaterThan($now) && $charge->lessThanOrEqualTo($now->copy()->addHours((int) config('billing.plan_change_lead_hours'))));
    }

    public function reportFailure(string $clinicSubscriptionId, Throwable $e): void
    {
        $subscription = $this->subscriptions->find($clinicSubscriptionId);

        $this->alerter->alert(
            OperatorAlertType::GatewayPlanChangeFailed,
            $clinicSubscriptionId,
            'A troca de plano da clínica não foi registrada no gateway depois das tentativas: a próxima renovação vem pelo plano anterior, recusada se o upgrade já foi pago e aceita se a troca era agendada, que passa para a cobrança seguinte. A reconciliação diária tenta de novo; conferir no painel.',
            [
                'clinic_id' => $subscription?->clinic_id,
                'gateway_subscription_id' => $subscription?->gateway_subscription_id,
                'error' => PiiScrubber::text($e->getMessage()),
            ],
        );
    }
}
