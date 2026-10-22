<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\DataSubjectRequestChannel;
use App\Enums\DataSubjectRequestOrigin;
use App\Enums\DataSubjectRequestStatus;
use App\Enums\DataSubjectRequestType;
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
            'type' => DataSubjectRequestType::Export,
            'status' => DataSubjectRequestStatus::Pending,
            'executed_by' => null,
            'executed_at' => null,
            'origin' => DataSubjectRequestOrigin::Subject,
            'registered_by' => null,
            'channel' => null,
            'notes' => null,
        ];
    }

    public function deletion(): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => DataSubjectRequestType::Deletion,
        ]);
    }

    public function registeredByClinic(User|string $registeredBy): static
    {
        return $this->state(fn (array $attributes) => [
            'origin' => DataSubjectRequestOrigin::Clinic,
            'registered_by' => $registeredBy instanceof User ? $registeredBy->id : $registeredBy,
            'channel' => DataSubjectRequestChannel::Phone,
            'notes' => fake()->sentence(),
        ]);
    }

    public function completed(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => DataSubjectRequestStatus::Completed,
            'executed_at' => now(),
        ]);
    }
}
