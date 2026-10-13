<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\BillingInterval;
use App\Enums\PlanCode;
use App\Enums\SubscriptionSource;
use App\Enums\SubscriptionStatus;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\Factory;

class ClinicSubscriptionFactory extends Factory
{
    protected $model = ClinicSubscription::class;

    public function definition(): array
    {
        return [
            'clinic_id' => Clinic::factory(),
            'plan' => PlanCode::Profissional,
            'interval' => null,
            'source' => SubscriptionSource::Manual,
            'status' => SubscriptionStatus::Active,
            'current_period_start' => now(),
            'current_period_end' => null,
        ];
    }

    public function plan(PlanCode $plan): static
    {
        return $this->state(fn (): array => ['plan' => $plan]);
    }

    public function until(CarbonInterface $end): static
    {
        return $this->state(fn (): array => ['current_period_end' => $end]);
    }

    public function legacy(): static
    {
        return $this->state(fn (): array => [
            'plan' => PlanCode::Premium,
            'source' => SubscriptionSource::Legacy,
        ]);
    }

    public function gateway(BillingInterval $interval = BillingInterval::Monthly): static
    {
        return $this->state(fn (): array => [
            'source' => SubscriptionSource::Gateway,
            'interval' => $interval,
            'amount_cents' => 24700,
            'current_period_end' => $interval === BillingInterval::Monthly ? now()->addMonthNoOverflow() : now()->addYear(),
            'gateway_subscription_id' => 'subs_'.fake()->unique()->bothify('????????????????'),
            'gateway_customer_id' => 'cust_'.fake()->bothify('????????????????'),
            'gateway_anchored_at' => fn (array $attributes): mixed => $attributes['current_period_start'],
        ]);
    }

    public function ended(): static
    {
        return $this->state(fn (): array => [
            'status' => SubscriptionStatus::Ended,
            'ended_at' => now(),
        ]);
    }
}
