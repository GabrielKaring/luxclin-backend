<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ConflictBlockedOperation;
use App\Enums\ResourceConflictKind;
use App\Models\Clinic;
use App\Models\ConflictBlockedEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ConflictBlockedEvent>
 */
class ConflictBlockedEventFactory extends Factory
{
    protected $model = ConflictBlockedEvent::class;

    public function definition(): array
    {
        return [
            'clinic_id' => Clinic::factory(),
            'actor_id' => null,
            'operation' => ConflictBlockedOperation::Create,
            'kind' => ResourceConflictKind::Professional,
            'resource_id' => $this->faker->uuid(),
            'requested_starts_at' => now()->addDay()->setTime(14, 0),
        ];
    }
}
