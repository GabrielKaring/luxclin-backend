<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Clinic;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Clinic>
 */
class ClinicFactory extends Factory
{
    protected $model = Clinic::class;

    public function definition(): array
    {
        return [
            'name'      => fake()->company(),
            'document'  => fake()->unique()->numerify('##.###.###/####-##'),
            'email'     => fake()->companyEmail(),
            'phone'     => fake()->phoneNumber(),
            'is_active' => true,
        ];
    }
}
