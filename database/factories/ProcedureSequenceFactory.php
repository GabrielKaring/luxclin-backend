<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\AgeBand;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\ProcedureSequence;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProcedureSequence>
 */
class ProcedureSequenceFactory extends Factory
{
    protected $model = ProcedureSequence::class;

    public function definition(): array
    {
        return [
            'clinic_id' => Clinic::factory(),
            'feature_date' => CarbonImmutable::now()->toDateString(),
            'feature_version' => 'v2',
            'age_band' => null,
            'procedure_id' => fn (array $attributes): string => Procedure::factory()
                ->create(['clinic_id' => $attributes['clinic_id']])
                ->id,
            'horizon_days' => 180,
            'cohort_size' => $this->faker->numberBetween(1, 200),
            'band_size' => $this->faker->numberBetween(200, 1000),
            'next_procedures' => [],
        ];
    }

    public function forBand(?AgeBand $band): static
    {
        return $this->state(fn (array $attributes): array => [
            'age_band' => $band?->value,
        ]);
    }

    /**
     * @param  list<array<string, int|float|string>>  $transitions
     */
    public function withTransitions(array $transitions): static
    {
        return $this->state(fn (array $attributes): array => [
            'next_procedures' => $transitions,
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
