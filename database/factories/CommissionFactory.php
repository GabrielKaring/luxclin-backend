<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\CommissionStatus;
use App\Enums\CommissionType;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Commission;
use App\Models\Procedure;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Commission>
 */
class CommissionFactory extends Factory
{
    protected $model = Commission::class;

    public function definition(): array
    {
        $price = fake()->randomFloat(2, 50, 500);
        $commissionValue = 10.00;

        return [
            'clinic_id' => Clinic::factory(),
            'appointment_id' => Appointment::factory(),
            'professional_id' => User::factory(),
            'procedure_id' => Procedure::factory(),
            'commission_type' => CommissionType::Percentage,
            'commission_value' => $commissionValue,
            'price' => $price,
            'amount' => round($price * ($commissionValue / 100), 2),
            'period' => now()->format('Y-m'),
            'status' => CommissionStatus::Open,
            'paid_at' => null,
        ];
    }
}
