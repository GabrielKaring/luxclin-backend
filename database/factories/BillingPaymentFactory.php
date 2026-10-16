<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\PaymentMethod;
use App\Models\BillingPayment;
use App\Models\ClinicSubscription;
use Illuminate\Database\Eloquent\Factories\Factory;

class BillingPaymentFactory extends Factory
{
    protected $model = BillingPayment::class;

    public function definition(): array
    {
        return [
            'clinic_id' => fn (array $attributes): string => ClinicSubscription::query()
                ->withoutGlobalScope('tenant')
                ->findOrFail($attributes['clinic_subscription_id'])
                ->clinic_id,
            'clinic_subscription_id' => ClinicSubscription::factory()->gateway(),
            'gateway_checkout_id' => 'bill_'.fake()->unique()->bothify('????????????????????????'),
            'amount_cents' => 24700,
            'method' => PaymentMethod::Card,
            'receipt_url' => null,
            'paid_at' => now(),
        ];
    }
}
