<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Clinic;
use App\Models\FeatureSnapshot;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FeatureSnapshot>
 */
class FeatureSnapshotFactory extends Factory
{
    protected $model = FeatureSnapshot::class;

    public function definition(): array
    {
        return [
            'clinic_id' => Clinic::factory(),
            'client_id' => User::factory(),
            'feature_date' => CarbonImmutable::now()->toDateString(),
            'feature_version' => 'v1',
            'history_days' => $this->faker->numberBetween(0, 720),
            'feature_values' => [],
        ];
    }

    /**
     * @param  array<string, float|null>  $values
     */
    public function withValues(array $values): static
    {
        return $this->state(fn (array $attributes): array => [
            'feature_values' => $values,
        ]);
    }

    public function on(CarbonImmutable|string $featureDate): static
    {
        return $this->state(fn (array $attributes): array => [
            'feature_date' => $featureDate instanceof CarbonImmutable
                ? $featureDate->toDateString()
                : $featureDate,
        ]);
    }
}
