<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\DTOs\Billing\GatewaySubscription;
use App\Enums\OperatorAlertType;
use App\Enums\SubscriptionSource;
use App\Enums\SubscriptionStatus;
use App\Enums\SubscriptionSyncOutcome;
use App\Models\ClinicSubscription;
use App\Repositories\Contracts\BillingAuditRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\ClinicSubscriptionRepositoryInterface;
use App\Services\Billing\Contracts\PaymentGatewayInterface;
use App\Services\Observability\OperatorAlerter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SubscriptionPaymentFailureService
{
    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly ClinicSubscriptionRepositoryInterface $subscriptions,
        private readonly BillingAuditRepositoryInterface $audit,
        private readonly PaymentGatewayInterface $gateway,
        private readonly OperatorAlerter $alerter,
        private readonly BillingNoticeService $notices,
    ) {}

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

        $settled = $this->settledFailure($subscription, $gatewaySubscriptionId, $retryNumber, $installmentId, $eventId);

        if ($settled !== null) {
            return $settled;
        }

        return $this->gatewayConfirmsSubscription($subscription)
            ? DB::transaction(fn (): SubscriptionSyncOutcome => $this->recordConfirmedPaymentFailure(
                $subscription,
                $gatewaySubscriptionId,
                $retryNumber,
                $installmentId,
                $eventId,
            ))
            : SubscriptionSyncOutcome::Rejected;
    }

    private function recordConfirmedPaymentFailure(ClinicSubscription $confirmed, string $gatewaySubscriptionId, ?int $retryNumber, ?string $installmentId, string $eventId): SubscriptionSyncOutcome
    {
        $clinic = $this->clinics->findForUpdate($confirmed->clinic_id);
        $subscription = $this->subscriptions->find($confirmed->id);

        if ($clinic === null || $subscription === null) {
            return SubscriptionSyncOutcome::Unmatched;
        }

        $settled = $this->settledFailure($subscription, $gatewaySubscriptionId, $retryNumber, $installmentId, $eventId);

        if ($settled !== null) {
            return $settled;
        }

        $this->audit->recordPaymentFailed($clinic, $subscription, $retryNumber, $installmentId, $eventId);
        $this->notices->paymentFailed($subscription);

        return SubscriptionSyncOutcome::Recorded;
    }

    // Já registrada, ou de uma assinatura que não é mais a vigente da clínica: não há o que registrar.
    private function settledFailure(ClinicSubscription $subscription, string $gatewaySubscriptionId, ?int $retryNumber, ?string $installmentId, string $eventId): ?SubscriptionSyncOutcome
    {
        if ($this->paymentFailureRecorded($subscription, $gatewaySubscriptionId, $retryNumber, $installmentId, $eventId)) {
            return SubscriptionSyncOutcome::AlreadyApplied;
        }

        return $this->isCurrentGatewaySubscription($subscription) ? null : $this->ignoreFailureOfReplaced($subscription);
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
        return match (true) {
            $remote === null => 'A assinatura da falha de cobrança não existe no gateway.',
            $remote->customerId !== $subscription->gateway_customer_id => 'A assinatura da falha de cobrança é de outro cliente no gateway.',
            $subscription->gateway_plan_change_price_id === null
                && $remote->amountCents !== $subscription->amount_cents => "A assinatura da falha de cobrança cobra {$remote->amountCents} centavos no gateway e a da clínica é de {$subscription->amount_cents}.",
            default => null,
        };
    }
}
