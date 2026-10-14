<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ClinicAccessStatus;
use App\Enums\PlanCode;
use App\Enums\PlanModule;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Repositories\Contracts\RoleRepositoryInterface;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Clinic>
 */
class ClinicFactory extends Factory
{
    protected $model = Clinic::class;

    public function definition(): array
    {
        return [
            'name' => fake()->company(),
            'document' => fake()->unique()->cnpj(false),
            'email' => fake()->companyEmail(),
            'phone' => fake()->phoneNumber(),
            'timezone' => 'America/Sao_Paulo',
            'opening_time' => '08:00',
            'closing_time' => '18:00',
            'is_active' => true,
            'financial_module_since' => now(),
        ];
    }

    public function trial(): static
    {
        return $this->state(fn (): array => [
            'access_status' => ClinicAccessStatus::Trial,
            'trial_ends_at' => now()->addDays((int) config('trial.duration_days')),
            'financial_module_since' => null,
        ]);
    }

    public function trialExpired(): static
    {
        return $this->state(fn (): array => [
            'access_status' => ClinicAccessStatus::TrialExpired,
            'trial_ends_at' => now()->subDay(),
            'financial_module_since' => null,
        ]);
    }

    public function subscribed(PlanCode $plan = PlanCode::Premium): static
    {
        return $this
            ->state(fn (): array => [
                'financial_module_since' => in_array(PlanModule::Financial, $plan->modules(), true) ? null : now(),
            ])
            ->afterCreating(
                fn (Clinic $clinic) => ClinicSubscription::factory()->plan($plan)->create(['clinic_id' => $clinic->id])
            );
    }

    public function founder(): static
    {
        return $this->state(fn (): array => ['founder_pricing' => true]);
    }

    public function configure(): static
    {
        return $this->afterCreating(
            fn (Clinic $clinic) => app(RoleRepositoryInterface::class)->provisionClinicRoles($clinic->id)
        );
    }
}
