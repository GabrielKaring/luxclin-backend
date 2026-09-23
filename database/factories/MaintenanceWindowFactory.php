<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\MaintenanceWindow;
use App\Models\Room;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<MaintenanceWindow>
 */
class MaintenanceWindowFactory extends Factory
{
    protected $model = MaintenanceWindow::class;

    public function definition(): array
    {
        $startsAt = Carbon::now()->addDay()->startOfHour();

        return [
            'maintainable_type' => Room::class,
            'maintainable_id' => Room::factory(),
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->copy()->addHours(4),
            'notes' => null,
        ];
    }
}
