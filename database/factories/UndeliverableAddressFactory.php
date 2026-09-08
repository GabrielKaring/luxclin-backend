<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\BounceClassification;
use App\Models\UndeliverableAddress;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UndeliverableAddress>
 */
class UndeliverableAddressFactory extends Factory
{
    protected $model = UndeliverableAddress::class;

    public function definition(): array
    {
        return [
            'address' => $this->faker->unique()->safeEmail(),
            'classification' => BounceClassification::Permanent,
            'blocked_until' => null,
            'reported_at' => now(),
        ];
    }

    /** Caixa cheia ou autorresposta: bloqueia com prazo, e volta a receber depois dele. */
    public function transient(int $hours = 72): static
    {
        return $this->state(fn (): array => [
            'classification' => BounceClassification::Transient,
            'blocked_until' => now()->addHours($hours),
        ]);
    }

    /** Prazo já vencido: o registro fica como histórico e não bloqueia mais. */
    public function expired(): static
    {
        return $this->state(fn (): array => [
            'classification' => BounceClassification::Transient,
            'blocked_until' => now()->subHour(),
        ]);
    }
}
