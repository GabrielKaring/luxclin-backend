<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\Weekday;
use App\Models\ClinicBusinessHour;
use App\Repositories\Contracts\ClinicBusinessHourRepositoryInterface;
use Illuminate\Support\Collection;
use RuntimeException;

class ClinicBusinessHourRepository implements ClinicBusinessHourRepositoryInterface
{
    public function forClinic(string $clinicId): Collection
    {
        return ClinicBusinessHour::query()
            ->where('clinic_id', $clinicId)
            ->orderBy('weekday')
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

    public function syncForClinic(string $clinicId, array $days): void
    {
        foreach ($days as $day) {
            $updated = ClinicBusinessHour::query()
                ->where('clinic_id', $clinicId)
                ->where('weekday', $day['weekday'])
                ->update([
                    'is_open' => $day['is_open'],
                    'opening_time' => $day['opening_time'],
                    'closing_time' => $day['closing_time'],
                ]);

            if ($updated === 0) {
                throw new RuntimeException(
                    "Clínica sem a linha do dia {$day['weekday']} na grade semanal: {$clinicId}."
                );
            }
        }
    }

    public function applyWindowForClinic(string $clinicId, string $openingTime, string $closingTime): void
    {
        ClinicBusinessHour::query()
            ->where('clinic_id', $clinicId)
            ->where('is_open', true)
            ->update([
                'opening_time' => $openingTime,
                'closing_time' => $closingTime,
            ]);
    }
}
