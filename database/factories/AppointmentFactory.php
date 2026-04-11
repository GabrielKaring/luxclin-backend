<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Appointment>
 */
class AppointmentFactory extends Factory
{
    protected $model = Appointment::class;

    public function definition(): array
    {
        $startsAt = fake()->dateTimeBetween('-1 month', '+1 month');

        return [
            'clinic_id'       => Clinic::factory(),
            'client_id'       => User::factory(),
            'professional_id' => User::factory(),
            'procedure_id'    => Procedure::factory(),
            'starts_at'       => $startsAt,
            'ends_at'         => (clone $startsAt)->modify('+1 hour'),
            'status'          => Appointment::STATUS_PENDING,
            'price'           => fake()->randomFloat(2, 50, 500),
            'notes'           => null,
            'cancelled_at'    => null,
        ];
    }
}
