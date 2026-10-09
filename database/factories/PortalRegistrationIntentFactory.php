<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Clinic;
use App\Models\PortalRegistrationIntent;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<PortalRegistrationIntent>
 */
class PortalRegistrationIntentFactory extends Factory
{
    protected $model = PortalRegistrationIntent::class;

    public function definition(): array
    {
        return [
            'clinic_id' => Clinic::factory(),
            'name' => $this->faker->name(),
            'email' => $this->faker->unique()->safeEmail(),
            'cpf' => $this->faker->unique()->numerify('###########'),
            'phone' => null,
            'token_hash' => hash('sha256', Str::random(64)),
            'expires_at' => now()->addHours((int) config('auth.registration_intent_expire_hours')),
        ];
    }
}
