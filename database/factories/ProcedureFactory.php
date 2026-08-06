<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\CommissionType;
use App\Models\Clinic;
use App\Models\Procedure;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Procedure>
 */
class ProcedureFactory extends Factory
{
    protected $model = Procedure::class;

    public function definition(): array
    {
        return [
            'clinic_id' => Clinic::factory(),
            'name' => fake()->words(3, true),
            'description' => fake()->sentence(),
            'duration_minutes' => fake()->randomElement([30, 45, 60, 90]),
            'price' => fake()->randomFloat(2, 50, 500),
            'commission_type' => CommissionType::Percentage,
            'commission_value' => 10.00,
            'available_online' => true,
            'is_active' => true,
        ];
    }
}
