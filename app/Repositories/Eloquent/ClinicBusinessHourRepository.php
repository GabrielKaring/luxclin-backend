<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\Weekday;
use App\Models\ClinicBusinessHour;
use App\Repositories\Contracts\ClinicBusinessHourRepositoryInterface;
use Illuminate\Support\Collection;

class ClinicBusinessHourRepository implements ClinicBusinessHourRepositoryInterface
{
    public function forClinic(string $clinicId): Collection
    {
        return ClinicBusinessHour::query()
            ->where('clinic_id', $clinicId)
            ->get()
            ->keyBy(fn (ClinicBusinessHour $hour): int => $hour->weekday->value);
    }

    public function seedForClinic(string $clinicId, string $openingTime, string $closingTime): void
    {
        $model = new ClinicBusinessHour;

        ClinicBusinessHour::query()->insert(
            array_map(fn (Weekday $weekday): array => [
                'id' => $model->newUniqueId(),
                'clinic_id' => $clinicId,
                'weekday' => $weekday->value,
                'is_open' => true,
                'opening_time' => $openingTime,
                'closing_time' => $closingTime,
                'created_at' => now(),
                'updated_at' => now(),
            ], Weekday::cases()),
        );
    }
}
