<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\BillingInterval;
use App\Enums\PlanCode;
use App\Models\BillingPrice;
use Illuminate\Database\Eloquent\Factories\Factory;

class BillingPriceFactory extends Factory
{
    protected $model = BillingPrice::class;

    public function definition(): array
    {
        return [
            'plan' => PlanCode::Profissional,
            'interval' => BillingInterval::Monthly,
            'amount_cents' => 24700,
            'founder' => false,
            'external_id' => 'luxclin-'.fake()->unique()->slug(3).'-v1',
            'gateway_product_id' => null,
            'active' => true,
        ];
    }

    public function founder(): static
    {
        return $this->state(fn (): array => ['founder' => true]);
    }
}
