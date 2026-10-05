<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Clinic;
use App\Repositories\Contracts\RoleRepositoryInterface;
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
            'name' => fake()->company(),
            'document' => fake()->unique()->cnpj(false),
            'email' => fake()->companyEmail(),
            'phone' => fake()->phoneNumber(),
            'timezone' => 'America/Sao_Paulo',
            'opening_time' => '08:00',
            'closing_time' => '18:00',
            'is_active' => true,
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(
            fn (Clinic $clinic) => app(RoleRepositoryInterface::class)->provisionClinicRoles($clinic->id)
        );
    }
}
