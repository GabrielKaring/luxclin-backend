<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\DTOs\Billing\BillingReconciliationEntry;
use App\DTOs\Billing\BillingReconciliationReport;
use App\DTOs\Billing\GatewaySubscription;
use App\Enums\OperatorAlertType;
use App\Enums\SubscriptionSyncOutcome;
use App\Exceptions\PaymentGatewayUnavailableException;
use App\Models\ClinicSubscription;
use App\Repositories\Contracts\BillingCheckoutRepositoryInterface;
use App\Repositories\Contracts\BillingPaymentRepositoryInterface;
use App\Repositories\Contracts\ClinicSubscriptionRepositoryInterface;
use App\Services\Billing\Contracts\PaymentGatewayInterface;
use App\Services\Observability\OperatorAlerter;
use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

class BillingReconciliationService
{
    public function __construct(
        private readonly BillingCheckoutRepositoryInterface $checkouts,
        private readonly ClinicSubscriptionRepositoryInterface $subscriptions,
        private readonly BillingPaymentRepositoryInterface $payments,
        private readonly SubscriptionSynchronizer $synchronizer,
        private readonly SubscriptionLifecycleService $lifecycle,
        private readonly SubscriptionCancellationSyncService $cancellations,
        private readonly PaymentGatewayInterface $gateway,
        private readonly OperatorAlerter $alerter,
        private readonly GatewayPlanChangeService $planChanges,
    ) {}

    // Cobre o webhook perdido: o checkout pago sem evento, a renovação paga sem evento e a assinatura que o
    // gateway cancelou ou mudou.
    public function run(): BillingReconciliationReport
    {
        $entries = [];
        $failed = [];

        foreach ($this->checkouts->allPending() as $checkout) {
            $outcome = $this->attempt($checkout->gateway_checkout_id, $failed, fn (): SubscriptionSyncOutcome => $this->synchronizer->sync($checkout->gateway_checkout_id));

            if ($outcome !== null) {
                $entries[] = new BillingReconciliationEntry($checkout->clinic_id, $checkout->gateway_checkout_id, $outcome);
            }
        }

        foreach ($this->subscriptions->currentFromGateway() as $subscription) {
            $gatewayId = (string) $subscription->gateway_subscription_id;
            $outcome = $this->attempt($gatewayId, $failed, fn (): ?SubscriptionSyncOutcome => $this->reconcile($subscription));

            if ($outcome !== null) {
                $entries[] = new BillingReconciliationEntry($subscription->clinic_id, $gatewayId, $outcome);
            }
        }

        return new BillingReconciliationReport($entries, $failed);
    }

    // O checkout ainda não pago não é falha: só não há nada a reconciliar nele hoje.
    private function attempt(string $gatewayId, array &$failed, Closure $reconcile): ?SubscriptionSyncOutcome
    {
        try {
            return $reconcile();
        } catch (PaymentGatewayUnavailableException $e) {
            if ($e->awaitingConfirmation) {
                return null;
            }

            Log::error('A reconciliação com o gateway de pagamento falhou num item.', ['gateway_id' => $gatewayId, ...$e->context()]);
        } catch (Throwable $e) {
            Log::error('A reconciliação com o gateway de pagamento falhou num item.', ['gateway_id' => $gatewayId, 'exception' => $e]);
        }

        $failed[] = $gatewayId;

        return null;
    }

    private function reconcile(ClinicSubscription $subscription): ?SubscriptionSyncOutcome
    {
        $remote = $this->gateway->subscription((string) $subscription->gateway_subscription_id);

        if ($remote === null || $remote->customerId !== $subscription->gateway_customer_id) {
            return $this->diverged($subscription, 'A assinatura da clínica não existe no gateway ou é de outro cliente.');
        }

        if (! $remote->active) {
            return $subscription->canceled_at === null
                ? $this->cancellations->applyCancellation($subscription, $remote, null)
                : null;
        }

        return $this->reconcileActive($subscription, $remote);
    }

    private function reconcileActive(ClinicSubscription $subscription, GatewaySubscription $remote): ?SubscriptionSyncOutcome
    {
        if ($subscription->canceled_at !== null) {
            return $this->diverged($subscription, 'A assinatura está cancelada na clínica e ativa no gateway, que ainda vai cobrar: cancelar no gateway.');
        }

        // Troca ainda não registrada no gateway: o upgrade pago que falhou pede de novo, e a agendada é
        // pedida na véspera da cobrança.
        if ($subscription->gateway_plan_change_price_id !== null && $subscription->gateway_plan_change_id === null) {
            $this->planChanges->request($subscription->id);
        }

        // Só o valor: a assinatura do gateway não traz o produto, e o checkout que a originou mostra o de
        // quando foi assinada, não o de depois de uma troca de plano. Com uma troca pedida, o gateway segue
        // no valor anterior até a renovação, que confere o valor novo.
        if ($subscription->gateway_plan_change_price_id === null && $remote->amountCents !== $subscription->amount_cents) {
            return $this->diverged($subscription, "O gateway cobra {$remote->amountCents} centavos e a assinatura da clínica é de {$subscription->amount_cents}: conferir o produto no gateway.");
        }

        return $subscription->current_period_end?->lessThanOrEqualTo(now()) === true
            ? $this->recoverRenewal($subscription)
            : null;
    }

    // Vencida aqui e ativa lá: a renovação pode ter sido paga sem o webhook chegar. Só se aplica a única
    // cobrança paga do cliente que o Luxclin não conhece, criada depois do início do período; havendo mais
    // de uma, ou nenhuma depois das retentativas, quem decide é o operador.
    private function recoverRenewal(ClinicSubscription $subscription): ?SubscriptionSyncOutcome
    {
        $paid = $this->gateway->paidSubscriptionCheckouts(
            (string) $subscription->gateway_customer_id,
            $subscription->current_period_start ?? $subscription->created_at,
        );
        $unknown = $this->unknownCheckouts($paid->ids);
        $undated = $this->unknownCheckouts($paid->undatedIds);

        return match (true) {
            $undated !== [] => $this->diverged($subscription, 'A assinatura venceu na clínica e o gateway tem cobranças pagas que o Luxclin não registrou e sem data legível ('.implode(', ', $undated).'): não dá para saber se são deste período, nada foi estendido, conferir e aplicar à mão.'),
            count($unknown) === 1 => $this->lifecycle->renew((string) $subscription->gateway_subscription_id, $unknown[0], null),
            count($unknown) > 1 => $this->diverged($subscription, 'A assinatura venceu na clínica e o gateway tem '.count($unknown).' cobranças pagas que o Luxclin não registrou ('.implode(', ', $unknown).'): nada foi estendido, conferir qual é a renovação e aplicar à mão.'),
            $subscription->current_period_end->copy()->addDays($this->planChanges->retryWindowDays())->lessThanOrEqualTo(now()) => $this->diverged($subscription, 'A assinatura venceu na clínica, as retentativas do gateway já acabaram e ela segue ativa lá, sem cobrança paga que o Luxclin consiga identificar: conferir se a renovação foi paga.'),
            default => null,
        };
    }

    private function unknownCheckouts(array $checkoutIds): array
    {
        return array_values(array_filter(
            $checkoutIds,
            fn (string $checkoutId): bool => $this->payments->findByGatewayCheckoutId($checkoutId) === null
                && $this->checkouts->findByGatewayId($checkoutId) === null,
        ));
    }

    private function diverged(ClinicSubscription $subscription, string $reason): SubscriptionSyncOutcome
    {
        $this->alerter->alert(OperatorAlertType::SubscriptionDiverged, (string) $subscription->gateway_subscription_id, $reason, [
            'clinic_id' => $subscription->clinic_id,
            'gateway_subscription_id' => $subscription->gateway_subscription_id,
        ]);

        return SubscriptionSyncOutcome::Rejected;
    }
}
