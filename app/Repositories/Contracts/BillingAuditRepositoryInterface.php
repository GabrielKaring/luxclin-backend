<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Enums\ClinicAccessStatus;
use App\Models\BillingPayment;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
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

    public function recordPaymentReversed(Clinic $clinic, ClinicAccessStatus $from, ?ClinicSubscription $subscription, BillingPayment $payment, CarbonInterface $previousPeriodEnd): void;
}
