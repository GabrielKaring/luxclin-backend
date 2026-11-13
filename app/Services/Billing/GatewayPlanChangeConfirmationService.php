<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\DTOs\Billing\GatewayPlanChange;
use App\Enums\OperatorAlertType;
use App\Enums\SubscriptionSyncOutcome;
use App\Models\ClinicSubscription;
use App\Repositories\Contracts\BillingAuditRepositoryInterface;
use App\Repositories\Contracts\BillingPriceRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\ClinicSubscriptionRepositoryInterface;
use App\Services\Observability\OperatorAlerter;

class GatewayPlanChangeConfirmationService
{
    private const API_CHANGE_SOURCE = 'API_CHANGE_PLAN';

    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly ClinicSubscriptionRepositoryInterface $subscriptions,
        private readonly BillingPriceRepositoryInterface $prices,
        private readonly BillingAuditRepositoryInterface $audit,
        private readonly OperatorAlerter $alerter,
    ) {}

    // A troca registrada no gateway só é anotada na trilha: quem aplica o plano novo é a renovação. O pedido
    // é procurado na trilha da clínica, porque a renovação limpa o id dele da assinatura.
    public function confirm(GatewayPlanChange $change): SubscriptionSyncOutcome
    {
        $subscription = $this->subscriptions->findByGatewayId($change->subscriptionId);
        $clinic = $subscription === null ? null : $this->clinics->find($subscription->clinic_id);

        // O alvo é o subu_: pelo subs_, a janela do alerta engoliria o da renovação paga da mesma assinatura.
        if ($subscription === null || $clinic === null) {
            $this->alerter->alert(
                OperatorAlertType::UnmatchedPayment,
                $change->pendingUpdateId,
                'Troca de plano no gateway de uma assinatura que nenhuma clínica tem: nada foi mudado, conferir no painel.',
                ['gateway_subscription_id' => $change->subscriptionId, 'pending_update_id' => $change->pendingUpdateId],
            );

            return SubscriptionSyncOutcome::Unmatched;
        }

        if (! $this->matchesRequest($subscription, $change)) {
            $this->alerter->alert(
                OperatorAlertType::GatewayPlanChangeDiverged,
                $change->pendingUpdateId,
                'Troca de plano no gateway que não confere com a pedida pelo Luxclin (feita fora da API, pedido desconhecido ou produto de outro plano): nada foi mudado, conferir no painel.',
                [
                    'clinic_id' => $subscription->clinic_id,
                    'gateway_subscription_id' => $change->subscriptionId,
                    'pending_update_id' => $change->pendingUpdateId,
                    'change_source' => $change->changeSource,
                    'product_id' => $change->productId,
                ],
            );

            return SubscriptionSyncOutcome::Rejected;
        }

        $this->audit->recordGatewayPlanChangeConfirmed($clinic, $subscription, $change);

        return SubscriptionSyncOutcome::Recorded;
    }

    private function matchesRequest(ClinicSubscription $subscription, GatewayPlanChange $change): bool
    {
        if ($change->changeSource !== self::API_CHANGE_SOURCE || $change->productId === null) {
            return false;
        }

        $request = $this->audit->gatewayPlanChangeRequest($subscription->clinic_id, $change->pendingUpdateId);
        $price = $this->prices->findByGatewayProduct($change->productId);

        return $request !== null
            && $price !== null
            && $request->subscriptionId === $change->subscriptionId
            && $price->plan === $request->plan
            && $price->interval === $request->interval;
    }
}
