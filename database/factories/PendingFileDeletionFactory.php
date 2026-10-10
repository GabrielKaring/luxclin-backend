<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\PendingFileDeletion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PendingFileDeletion>
 */
class PendingFileDeletionFactory extends Factory
{
    protected $model = PendingFileDeletion::class;

    public function definition(): array
    {
        return [
            'disk' => config('clinical.disk'),
            'path' => 'clinics/'.$this->faker->uuid().'/'.$this->faker->uuid().'.jpg',
            'attempts' => 1,
            'last_attempted_at' => now(),
        ];
    }
}
