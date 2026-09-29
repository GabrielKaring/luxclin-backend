<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\ProfessionalProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProfessionalProfile>
 */
class ProfessionalProfileFactory extends Factory
{
    protected $model = ProfessionalProfile::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'clinic_id' => fn (array $attributes): ?string => User::query()->whereKey($attributes['user_id'])->value('clinic_id'),
            'job_title' => $this->faker->randomElement(['Biomédica esteta', 'Dermatologista', 'Esteticista']),
            'council_registration' => 'CRBM '.$this->faker->numerify('#####'),
        ];
    }
}
