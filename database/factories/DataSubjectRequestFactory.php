<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Clinic;
use App\Models\DataSubjectRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DataSubjectRequest>
 */
class DataSubjectRequestFactory extends Factory
{
    protected $model = DataSubjectRequest::class;

    public function definition(): array
    {
        return [
            'clinic_id' => Clinic::factory(),
            'client_id' => User::factory(),
            'type' => DataSubjectRequest::TYPE_EXPORT,
            'status' => DataSubjectRequest::STATUS_PENDING,
            'executed_by' => null,
            'executed_at' => null,
        ];
    }

    public function deletion(): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => DataSubjectRequest::TYPE_DELETION,
        ]);
    }

    public function completed(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => DataSubjectRequest::STATUS_COMPLETED,
            'executed_at' => now(),
        ]);
    }
}
