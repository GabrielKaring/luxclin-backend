<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use App\Enums\ClinicAccessStatus;
use App\Enums\GatewayCancellationReason;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\ClinicSubscriptionRepositoryInterface;
use Carbon\CarbonInterface;

class ClinicAccessService
{
    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly ClinicSubscriptionRepositoryInterface $subscriptions,
        private readonly ClinicTrialService $trials,
    ) {}

    public function accessOf(Clinic $clinic): ClinicAccess
    {
        return $this->accessWith($clinic, $this->subscriptionOf($clinic));
    }

    public function accessWith(Clinic $clinic, ?ClinicSubscription $subscription): ClinicAccess
    {
        $status = $this->statusAt($clinic, $subscription, now());

        return match ($status) {
            ClinicAccessStatus::Trial => new ClinicAccess($status, trialEndsAt: $clinic->trial_ends_at),
            ClinicAccessStatus::TrialExpired => new ClinicAccess(
                $status,
                trialEndsAt: $clinic->trial_ends_at,
                deletionAt: $this->trials->deletionAt($clinic),
            ),
            ClinicAccessStatus::Active,
            ClinicAccessStatus::PastDue,
            ClinicAccessStatus::Suspended,
            ClinicAccessStatus::Canceled,
            ClinicAccessStatus::Blocked => new ClinicAccess(
                $status,
                currentPeriodEnd: $subscription?->current_period_end,
                graceEndsAt: $this->graceEndsAt($subscription),
                blockedAt: $this->blockedAt($subscription),
            ),
        };
    }

    public function allowsWrites(Clinic $clinic): bool
    {
        return $this->accessOf($clinic)->status->allowsWrites();
    }

    // O status gravado na clínica só diz em que régua ela está; dentro da régua da
    // assinatura, quem decide são as datas, para que a rotina parada não estenda acesso.
    public function statusAt(Clinic $clinic, ?ClinicSubscription $subscription, CarbonInterface $now): ClinicAccessStatus
    {
        return match ($clinic->access_status) {
            ClinicAccessStatus::Trial => $this->trials->isTrialRunning($clinic, $now)
                ? ClinicAccessStatus::Trial
                : ClinicAccessStatus::TrialExpired,
            ClinicAccessStatus::TrialExpired => ClinicAccessStatus::TrialExpired,
            ClinicAccessStatus::Active,
            ClinicAccessStatus::PastDue,
            ClinicAccessStatus::Suspended,
            ClinicAccessStatus::Canceled,
            ClinicAccessStatus::Blocked => $this->subscriptionStatusAt($subscription, $now),
        };
    }

    // Grava na clínica o estado que as datas da assinatura dão agora (pagamento, cancelamento, estorno).
    public function refreshStatus(Clinic $clinic, ?ClinicSubscription $subscription): Clinic
    {
        $status = $this->statusAt($clinic, $subscription, now());

        return $status === $clinic->access_status
            ? $clinic
            : $this->clinics->update($clinic, ['access_status' => $status]);
    }

    // Cancelada já em atraso segue a régua do atraso: o cancelamento não encurta a tolerância nem a
    // leitura de quem já devia. O gateway que desiste depois das tentativas cancela por falta de
    // pagamento mesmo antes do fim local, que fica à frente da cobrança dele pelos dias creditados.
    public function canceledWithinPeriod(ClinicSubscription $subscription): bool
    {
        return $subscription->canceled_at !== null
            && $subscription->gateway_cancel_reason !== GatewayCancellationReason::PaymentRetriesExhausted->value
            && ($subscription->current_period_end === null
                || $subscription->canceled_at->lessThanOrEqualTo($subscription->current_period_end));
    }

    public function subscriptionOf(Clinic $clinic): ?ClinicSubscription
    {
        return $clinic->access_status->followsSubscription()
            ? $this->subscriptions->currentFor($clinic->id)
            : null;
    }

    private function subscriptionStatusAt(?ClinicSubscription $subscription, CarbonInterface $now): ClinicAccessStatus
    {
        $periodEnd = $subscription?->current_period_end;

        if ($periodEnd === null || $now->lessThan($periodEnd)) {
            return ClinicAccessStatus::Active;
        }

        if ($now->greaterThanOrEqualTo($this->blockedAt($subscription))) {
            return ClinicAccessStatus::Blocked;
        }

        if ($this->canceledWithinPeriod($subscription)) {
            return ClinicAccessStatus::Canceled;
        }

        return $now->lessThan($this->graceEndsAt($subscription))
            ? ClinicAccessStatus::PastDue
            : ClinicAccessStatus::Suspended;
    }

    private function graceEndsAt(?ClinicSubscription $subscription): ?CarbonInterface
    {
        if ($subscription?->current_period_end === null || $this->canceledWithinPeriod($subscription)) {
            return null;
        }

        return $subscription->current_period_end->copy()->addDays($this->graceDays());
    }

    private function blockedAt(?ClinicSubscription $subscription): ?CarbonInterface
    {
        if ($subscription?->current_period_end === null) {
            return null;
        }

        $readOnlyFrom = $this->graceEndsAt($subscription) ?? $subscription->current_period_end;

        return $readOnlyFrom->copy()->addDays($this->readOnlyDays());
    }

    private function graceDays(): int
    {
        return (int) config('billing.grace_days');
    }

    private function readOnlyDays(): int
    {
        return (int) config('billing.read_only_days');
    }
}
