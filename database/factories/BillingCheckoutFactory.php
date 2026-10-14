<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\BillingInterval;
use App\Enums\CheckoutPurpose;
use App\Enums\CheckoutStatus;
use App\Enums\PlanCode;
use App\Models\BillingCheckout;
use App\Models\BillingPrice;
use App\Models\Clinic;
use Illuminate\Database\Eloquent\Factories\Factory;

class BillingCheckoutFactory extends Factory
{
    protected $model = BillingCheckout::class;

    public function definition(): array
    {
        $checkoutId = 'bill_'.fake()->unique()->bothify('????????????????????????');

        return [
            'clinic_id' => Clinic::factory(),
            'billing_price_id' => BillingPrice::factory(),
            'plan' => PlanCode::Profissional,
            'interval' => BillingInterval::Monthly,
            'purpose' => CheckoutPurpose::New,
            'status' => CheckoutStatus::Pending,
            'amount_cents' => 24700,
            'gateway_checkout_id' => $checkoutId,
            'gateway_customer_id' => 'cust_'.fake()->bothify('????????????????????????'),
            'url' => "https://app.abacatepay.com/pay/{$checkoutId}",
        ];
    }

    public function forPrice(BillingPrice $price): static
    {
        return $this->state(fn (): array => [
            'billing_price_id' => $price->id,
            'plan' => $price->plan,
            'interval' => $price->interval,
            'amount_cents' => $price->amount_cents,
        ]);
    }

    public function discarded(): static
    {
        return $this->state(fn (): array => [
            'status' => CheckoutStatus::Discarded,
            'discarded_at' => now(),
        ]);
    }
}
