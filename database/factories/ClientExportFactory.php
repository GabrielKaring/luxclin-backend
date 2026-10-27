<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ClientExportStatus;
use App\Models\ClientExport;
use App\Models\Clinic;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ClientExport>
 */
class ClientExportFactory extends Factory
{
    protected $model = ClientExport::class;

    public function definition(): array
    {
        return [
            'clinic_id' => Clinic::factory(),
            'requested_by' => fn (array $attributes): string => User::factory()
                ->create(['clinic_id' => $attributes['clinic_id']])
                ->id,
            'status' => ClientExportStatus::Pending,
            'full_identity' => true,
            'disk' => (string) config('clinical.disk', 'clinical'),
            'path' => null,
            'row_count' => null,
            'expires_at' => now()->addDay(),
        ];
    }
}
