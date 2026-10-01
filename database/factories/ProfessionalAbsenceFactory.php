<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\ProfessionalAbsence;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<ProfessionalAbsence>
 */
class ProfessionalAbsenceFactory extends Factory
{
    protected $model = ProfessionalAbsence::class;

    public function definition(): array
    {
        $startsAt = Carbon::now()->addDay()->startOfHour();

        return [
            'user_id' => User::factory(),
            'clinic_id' => fn (array $attributes): ?string => User::query()->whereKey($attributes['user_id'])->value('clinic_id'),
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->copy()->addHours(8),
            'reason' => null,
        ];
    }
}
