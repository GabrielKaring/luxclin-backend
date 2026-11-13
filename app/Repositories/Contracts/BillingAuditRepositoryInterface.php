<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\DTOs\Billing\GatewayPlanChange;
use App\DTOs\Billing\RequestedGatewayPlanChange;
use App\Enums\ClinicAccessStatus;
use App\Enums\PlanCode;
use App\Models\BillingPayment;
use App\Models\BillingPrice;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Models\User;
use Carbon\CarbonInterface;

interface BillingAuditRepositoryInterface
{
    public function recordAccessChange(Clinic $clinic, ClinicAccessStatus $from, ?ClinicSubscription $subscription): void;

    public function recordFounderPricingRemoved(Clinic $clinic, ?ClinicSubscription $subscription): void;

    public function recordSubscriptionActivated(Clinic $clinic, ClinicAccessStatus $from, ClinicSubscription $subscription, BillingPayment $payment, int $creditedSeconds): void;

    public function recordSubscriptionRenewed(Clinic $clinic, ClinicAccessStatus $from, ClinicSubscription $subscription, BillingPayment $payment, CarbonInterface $previousPeriodEnd): void;

    public function recordPaymentFailed(Clinic $clinic, ClinicSubscription $subscription, ?int $retryNumber, ?string $installmentId, string $eventId): void;

    public function paymentFailureRecorded(string $clinicId, string $gatewaySubscriptionId, ?int $retryNumber, ?string $installmentId): bool;

    public function paymentFailureRecordedForEvent(string $clinicId, string $eventId): bool;

    public function recordSubscriptionCanceled(Clinic $clinic, ClinicAccessStatus $from, ClinicSubscription $subscription, ?string $reportedReason): void;

    public function recordCancellationRequested(Clinic $clinic, ClinicAccessStatus $from, ClinicSubscription $subscription, User $requester, ?PlanCode $undonePlan): void;

    public function recordPaymentReversed(Clinic $clinic, ClinicAccessStatus $from, ?ClinicSubscription $subscription, BillingPayment $payment, CarbonInterface $previousPeriodEnd): void;

    public function recordPlanUpgraded(Clinic $clinic, ClinicSubscription $subscription, BillingPayment $payment, PlanCode $from): void;

    public function recordPlanChangeScheduled(Clinic $clinic, ClinicSubscription $subscription): void;

    public function recordScheduledPlanChangeUndone(Clinic $clinic, ClinicSubscription $subscription, PlanCode $scheduledPlan): void;

    public function recordScheduledPlanChangeApplied(Clinic $clinic, ClinicSubscription $subscription, PlanCode $from): void;

    public function recordScheduledPlanChangePostponed(Clinic $clinic, ClinicSubscription $subscription, ?CarbonInterface $previousChangeAt): void;

    public function recordGatewayPlanChangeRequested(Clinic $clinic, ClinicSubscription $subscription, BillingPrice $price): void;

    public function gatewayPlanChangeRequest(string $clinicId, string $gatewayPlanChangeId): ?RequestedGatewayPlanChange;

    public function recordGatewayPlanChangeConfirmed(Clinic $clinic, ClinicSubscription $subscription, GatewayPlanChange $change): void;
}
