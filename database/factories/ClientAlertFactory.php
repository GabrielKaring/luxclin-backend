<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ClientAlertType;
use App\Models\ClientAlert;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ClientAlert>
 */
class ClientAlertFactory extends Factory
{
    protected $model = ClientAlert::class;

    public function definition(): array
    {
        return [
            'type' => ClientAlertType::Caution,
            'description' => $this->faker->sentence(4),
        ];
    }

    public function allergy(): self
    {
        return $this->state(fn (): array => ['type' => ClientAlertType::Allergy]);
    }
}
