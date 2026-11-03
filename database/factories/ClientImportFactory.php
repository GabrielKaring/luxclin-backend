<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ClientImportStatus;
use App\Models\ClientImport;
use App\Models\Clinic;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ClientImport>
 */
class ClientImportFactory extends Factory
{
    protected $model = ClientImport::class;

    public function definition(): array
    {
        return [
            'clinic_id' => Clinic::factory(),
            'requested_by' => fn (array $attributes): string => User::factory()
                ->create(['clinic_id' => $attributes['clinic_id']])
                ->id,
            'status' => ClientImportStatus::Analyzed,
            'disk' => (string) config('clinical.disk', 'clinical'),
            'header' => ['Nome completo', 'CPF', 'Data de nascimento', 'Telefone'],
            'mapping' => ['full_name' => 0, 'cpf' => 1, 'birth_date' => 2, 'phone' => 3],
            'default_gender' => null,
            'total_rows' => 0,
            'processed_rows' => 0,
            'totals' => ['rows' => 0, 'valid' => 0, 'duplicated' => 0, 'rejected' => 0],
            'expires_at' => now()->addDay(),
        ];
    }

    public function analyzing(): static
    {
        return $this->state(fn (): array => ['status' => ClientImportStatus::Analyzing, 'totals' => null]);
    }
}
