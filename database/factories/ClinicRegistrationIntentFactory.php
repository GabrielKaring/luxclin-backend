<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\ClinicRegistrationIntent;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ClinicRegistrationIntent>
 */
class ClinicRegistrationIntentFactory extends Factory
{
    protected $model = ClinicRegistrationIntent::class;

    public function definition(): array
    {
        return [
            'clinic_name' => 'Clínica '.$this->faker->unique()->lastName(),
            'owner_name' => $this->faker->name(),
            'email' => $this->faker->unique()->safeEmail(),
            'token_hash' => hash('sha256', Str::random(64)),
            'terms_version' => (string) config('legal.terms_version'),
            'terms_accepted_at' => now(),
            'terms_accepted_ip' => $this->faker->ipv4(),
            'expires_at' => now()->addHours((int) config('auth.registration_intent_expire_hours')),
        ];
    }
}
