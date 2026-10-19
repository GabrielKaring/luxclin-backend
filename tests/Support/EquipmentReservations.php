<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\Appointment;
use App\Models\Equipment;
use App\Models\Procedure;

final class EquipmentReservations
{
    public static function require(Procedure $procedure, Equipment ...$equipment): Procedure
    {
        $procedure->equipment()->syncWithoutDetaching(self::ids($equipment));

        return $procedure;
    }

    public static function reserve(Appointment $appointment, Equipment ...$equipment): Appointment
    {
        $appointment->equipment()->attach(self::ids($equipment), [
            'starts_at' => $appointment->starts_at,
            'ends_at' => $appointment->ends_at,
            'occupies_agenda' => $appointment->status->occupiesAgenda(),
        ]);

        return $appointment;
    }

    /**
     * @param  array<int, Equipment>  $equipment
     * @return list<string>
     */
    private static function ids(array $equipment): array
    {
        return array_values(array_map(fn (Equipment $item): string => $item->id, $equipment));
    }
}
