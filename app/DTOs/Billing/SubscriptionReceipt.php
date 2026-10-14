<?php

declare(strict_types=1);

namespace App\DTOs\Billing;

use App\Enums\BillingInterval;
use App\Enums\PaymentMethod;
use App\Enums\PlanCode;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

readonly class SubscriptionReceipt
{
    public function __construct(
        public string $paymentId,
        public ?string $gatewayPaymentId,
        public string $clinicName,
        public ?string $clinicLegalName,
        public ?string $clinicDocument,
        public string $timezone,
        public int $amountCents,
        public PlanCode $plan,
        public ?BillingInterval $interval,
        public ?CarbonInterface $periodStart,
        public ?CarbonInterface $periodEnd,
        public CarbonInterface $paidAt,
        public ?PaymentMethod $method,
    ) {}

    public static function fromArray(array $data): self
    {
        return new self(
            $data['payment_id'],
            $data['gateway_payment_id'],
            $data['clinic_name'],
            $data['clinic_legal_name'],
            $data['clinic_document'],
            $data['timezone'],
            (int) $data['amount_cents'],
            PlanCode::from($data['plan']),
            $data['interval'] === null ? null : BillingInterval::from($data['interval']),
            $data['period_start'] === null ? null : CarbonImmutable::parse($data['period_start']),
            $data['period_end'] === null ? null : CarbonImmutable::parse($data['period_end']),
            CarbonImmutable::parse($data['paid_at']),
            $data['method'] === null ? null : PaymentMethod::from($data['method']),
        );
    }

    public function toArray(): array
    {
        return [
            'payment_id' => $this->paymentId,
            'gateway_payment_id' => $this->gatewayPaymentId,
            'clinic_name' => $this->clinicName,
            'clinic_legal_name' => $this->clinicLegalName,
            'clinic_document' => $this->clinicDocument,
            'timezone' => $this->timezone,
            'amount_cents' => $this->amountCents,
            'plan' => $this->plan->value,
            'interval' => $this->interval?->value,
            'period_start' => $this->periodStart?->toIso8601ZuluString(),
            'period_end' => $this->periodEnd?->toIso8601ZuluString(),
            'paid_at' => $this->paidAt->toIso8601ZuluString(),
            'method' => $this->method?->value,
        ];
    }
}
