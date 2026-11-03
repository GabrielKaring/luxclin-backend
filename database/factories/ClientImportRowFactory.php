<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ClientImportRowStatus;
use App\Models\ClientImport;
use App\Models\ClientImportRow;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ClientImportRow>
 */
class ClientImportRowFactory extends Factory
{
    protected $model = ClientImportRow::class;

    public function definition(): array
    {
        return [
            'client_import_id' => ClientImport::factory(),
            'clinic_id' => fn (array $attributes): string => ClientImport::query()
                ->withoutGlobalScope('tenant')
                ->findOrFail($attributes['client_import_id'])
                ->clinic_id,
            'line' => fake()->unique()->numberBetween(2, 2001),
            'values' => [],
            'cpf' => null,
            'payload' => [],
            'status' => ClientImportRowStatus::Valid,
            'errors' => [],
            'warnings' => [],
            'client_id' => null,
        ];
    }
}
