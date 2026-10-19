<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ClinicalRecordStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\ClinicalRecord;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ClinicalRecord>
 */
class ClinicalRecordFactory extends Factory
{
    protected $model = ClinicalRecord::class;

    public function definition(): array
    {
        return [
            'clinic_id' => Clinic::factory(),
            'appointment_id' => Appointment::factory(),
            'client_id' => User::factory(),
            'professional_id' => User::factory(),
            'notes' => fake()->paragraph(),
            'skin_observations' => ['hidratada', 'sem lesões'],
            'applied_products' => ['Ácido hialurônico'],
            'status' => ClinicalRecordStatus::Draft,
            'finalized_at' => null,
        ];
    }

    public function finalized(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => ClinicalRecordStatus::Finalized,
            'finalized_at' => now(),
        ]);
    }
}
