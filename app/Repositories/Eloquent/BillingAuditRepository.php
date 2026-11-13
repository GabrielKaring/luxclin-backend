<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\DTOs\Billing\GatewayPlanChange;
use App\DTOs\Billing\RequestedGatewayPlanChange;
use App\Enums\ActivityLogName;
use App\Enums\BillingActivity;
use App\Enums\BillingInterval;
use App\Enums\ClinicAccessStatus;
use App\Enums\PaymentReversal;
use App\Enums\PlanCode;
use App\Models\BillingPayment;
use App\Models\BillingPrice;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Models\User;
use App\Repositories\Contracts\BillingAuditRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Spatie\Activitylog\Models\Activity;

class BillingAuditRepository implements BillingAuditRepositoryInterface
{
    public function recordAccessChange(Clinic $clinic, ClinicAccessStatus $from, ?ClinicSubscription $subscription): void
    {
        $this->record($clinic, BillingActivity::AccessChanged, $subscription, [
            'old' => $from->value,
            'new' => $clinic->access_status->value,
        ]);
    }

    public function recordFounderPricingRemoved(Clinic $clinic, ?ClinicSubscription $subscription): void
    {
        $this->record($clinic, BillingActivity::FounderPricingRemoved, $subscription, [
            'access_status' => $clinic->access_status->value,
        ]);
    }

    public function recordSubscriptionActivated(Clinic $clinic, ClinicAccessStatus $from, ClinicSubscription $subscription, BillingPayment $payment, int $creditedSeconds): void
    {
        $this->record($clinic, BillingActivity::SubscriptionActivated, $subscription, [
            'old' => $from->value,
            'new' => $clinic->access_status->value,
            'plan' => $subscription->plan->value,
            'interval' => $subscription->interval?->value,
            'gateway_subscription_id' => $subscription->gateway_subscription_id,
            'gateway_checkout_id' => $payment->gateway_checkout_id,
            'payment_id' => $payment->id,
            'amount_cents' => $payment->amount_cents,
            'credited_seconds' => $creditedSeconds,
        ]);
    }

    public function recordSubscriptionRenewed(Clinic $clinic, ClinicAccessStatus $from, ClinicSubscription $subscription, BillingPayment $payment, CarbonInterface $previousPeriodEnd): void
    {
        $this->record($clinic, BillingActivity::SubscriptionRenewed, $subscription, [
            'old' => $from->value,
            'new' => $clinic->access_status->value,
            'gateway_subscription_id' => $subscription->gateway_subscription_id,
            'gateway_checkout_id' => $payment->gateway_checkout_id,
            'payment_id' => $payment->id,
            'amount_cents' => $payment->amount_cents,
            'previous_period_end' => $previousPeriodEnd->toISOString(),
        ]);
    }

    public function recordPaymentFailed(Clinic $clinic, ClinicSubscription $subscription, ?int $retryNumber, ?string $installmentId, string $eventId): void
    {
        $this->record($clinic, BillingActivity::PaymentFailed, $subscription, [
            'gateway_subscription_id' => $subscription->gateway_subscription_id,
            'retry_number' => $retryNumber === null ? null : (string) $retryNumber,
            'installment_id' => $installmentId,
            'event_id' => $eventId,
        ]);
    }

    public function paymentFailureRecorded(string $clinicId, string $gatewaySubscriptionId, ?int $retryNumber, ?string $installmentId): bool
    {
        return $this->paymentFailures($clinicId)
            ->where('properties->gateway_subscription_id', $gatewaySubscriptionId)
            ->where('properties->retry_number', $retryNumber === null ? null : (string) $retryNumber)
            ->where('properties->installment_id', $installmentId)
            ->exists();
    }

    public function paymentFailureRecordedForEvent(string $clinicId, string $eventId): bool
    {
        return $this->paymentFailures($clinicId)
            ->where('properties->event_id', $eventId)
            ->exists();
    }

    public function recordSubscriptionCanceled(Clinic $clinic, ClinicAccessStatus $from, ClinicSubscription $subscription, ?string $reportedReason): void
    {
        $this->record($clinic, BillingActivity::SubscriptionCanceled, $subscription, [
            'old' => $from->value,
            'new' => $clinic->access_status->value,
            'gateway_subscription_id' => $subscription->gateway_subscription_id,
            'reported_reason' => $reportedReason,
        ]);
    }

    public function recordCancellationRequested(Clinic $clinic, ClinicAccessStatus $from, ClinicSubscription $subscription, User $requester, ?PlanCode $undonePlan): void
    {
        $this->record($clinic, BillingActivity::CancellationRequested, $subscription, [
            'old' => $from->value,
            'new' => $clinic->access_status->value,
            'gateway_subscription_id' => $subscription->gateway_subscription_id,
            'requested_by' => $requester->id,
            'reason' => $subscription->cancellation_reason?->value,
            'undone_plan' => $undonePlan?->value,
        ]);
    }

    public function recordPaymentReversed(Clinic $clinic, ClinicAccessStatus $from, ?ClinicSubscription $subscription, BillingPayment $payment, CarbonInterface $previousPeriodEnd): void
    {
        $activity = match ($payment->reversal) {
            PaymentReversal::Refund => BillingActivity::PaymentRefunded,
            PaymentReversal::Chargeback => BillingActivity::PaymentChargedBack,
        };

        $this->record($clinic, $activity, $subscription, [
            'old' => $from->value,
            'new' => $clinic->access_status->value,
            'gateway_subscription_id' => $subscription?->gateway_subscription_id,
            'gateway_checkout_id' => $payment->gateway_checkout_id,
            'payment_id' => $payment->id,
            'amount_cents' => $payment->amount_cents,
            'previous_period_end' => $previousPeriodEnd->toISOString(),
        ]);
    }

    public function recordPlanUpgraded(Clinic $clinic, ClinicSubscription $subscription, BillingPayment $payment, PlanCode $from): void
    {
        $this->record($clinic, BillingActivity::PlanUpgraded, $subscription, [
            'old' => $from->value,
            'new' => $subscription->plan->value,
            'gateway_subscription_id' => $subscription->gateway_subscription_id,
            'gateway_checkout_id' => $payment->gateway_checkout_id,
            'payment_id' => $payment->id,
            'amount_cents' => $payment->amount_cents,
        ]);
    }

    public function recordPlanChangeScheduled(Clinic $clinic, ClinicSubscription $subscription): void
    {
        $this->record($clinic, BillingActivity::PlanChangeScheduled, $subscription, [
            'old' => $subscription->plan->value,
            'new' => $subscription->scheduled_plan?->value,
            'interval' => $subscription->scheduled_interval?->value,
            'effective_at' => $subscription->scheduled_change_at?->toISOString(),
        ]);
    }

    public function recordScheduledPlanChangeUndone(Clinic $clinic, ClinicSubscription $subscription, PlanCode $scheduledPlan): void
    {
        $this->record($clinic, BillingActivity::ScheduledPlanChangeUndone, $subscription, [
            'plan' => $subscription->plan->value,
            'undone_plan' => $scheduledPlan->value,
        ]);
    }

    public function recordScheduledPlanChangeApplied(Clinic $clinic, ClinicSubscription $subscription, PlanCode $from): void
    {
        $this->record($clinic, BillingActivity::ScheduledPlanChangeApplied, $subscription, [
            'old' => $from->value,
            'new' => $subscription->plan->value,
            'interval' => $subscription->interval?->value,
            'amount_cents' => $subscription->amount_cents,
        ]);
    }

    public function recordScheduledPlanChangePostponed(Clinic $clinic, ClinicSubscription $subscription, ?CarbonInterface $previousChangeAt): void
    {
        $this->record($clinic, BillingActivity::ScheduledPlanChangePostponed, $subscription, [
            'plan' => $subscription->plan->value,
            'scheduled_plan' => $subscription->scheduled_plan?->value,
            'interval' => $subscription->scheduled_interval?->value,
            'previous_effective_at' => $previousChangeAt?->toISOString(),
            'effective_at' => $subscription->scheduled_change_at?->toISOString(),
        ]);
    }

    public function recordGatewayPlanChangeRequested(Clinic $clinic, ClinicSubscription $subscription, BillingPrice $price): void
    {
        $this->record($clinic, BillingActivity::GatewayPlanChangeRequested, $subscription, [
            'gateway_subscription_id' => $subscription->gateway_subscription_id,
            'gateway_plan_change_id' => $subscription->gateway_plan_change_id,
            'plan' => $price->plan->value,
            'interval' => $price->interval->value,
            'amount_cents' => $price->amount_cents,
        ]);
    }

    public function gatewayPlanChangeRequest(string $clinicId, string $gatewayPlanChangeId): ?RequestedGatewayPlanChange
    {
        $request = $this->clinicActivities(BillingActivity::GatewayPlanChangeRequested, $clinicId)
            ->where('properties->gateway_plan_change_id', $gatewayPlanChangeId)
            ->latest('id')
            ->first();

        return $request === null ? null : new RequestedGatewayPlanChange(
            $request->properties->get('gateway_subscription_id'),
            PlanCode::from($request->properties->get('plan')),
            BillingInterval::from($request->properties->get('interval')),
        );
    }

    public function recordGatewayPlanChangeConfirmed(Clinic $clinic, ClinicSubscription $subscription, GatewayPlanChange $change): void
    {
        $this->record($clinic, BillingActivity::GatewayPlanChangeConfirmed, $subscription, [
            'gateway_subscription_id' => $subscription->gateway_subscription_id,
            'pending_update_id' => $change->pendingUpdateId,
            'change_source' => $change->changeSource,
            'status' => $change->status,
            'product_id' => $change->productId,
        ]);
    }

    private function paymentFailures(string $clinicId): Builder
    {
        return $this->clinicActivities(BillingActivity::PaymentFailed, $clinicId);
    }

    private function clinicActivities(BillingActivity $activity, string $clinicId): Builder
    {
        return Activity::query()
            ->where('log_name', ActivityLogName::Billing->value)
            ->where('description', $activity->value)
            ->where('subject_type', (new Clinic)->getMorphClass())
            ->where('subject_id', $clinicId);
    }

    private function record(Clinic $clinic, BillingActivity $activity, ?ClinicSubscription $subscription, array $properties): void
    {
        activity()
            ->useLog(ActivityLogName::Billing->value)
            ->performedOn($clinic)
            ->withProperties([
                ...$properties,
                'subscription_id' => $subscription?->id,
                'current_period_end' => $subscription?->current_period_end?->toISOString(),
                'canceled_at' => $subscription?->canceled_at?->toISOString(),
            ])
            ->log($activity->value);
    }
}
