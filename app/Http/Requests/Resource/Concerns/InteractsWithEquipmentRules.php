<?php

declare(strict_types=1);

namespace App\Http\Requests\Resource\Concerns;

use Illuminate\Validation\Rule;

trait InteractsWithEquipmentRules
{
    /**
     * Regras de validação compartilhadas entre criação e atualização de equipamentos.
     *
     * @return array<string, mixed>
     */
    protected function equipmentRules(?string $ignoreId = null): array
    {
        $clinicId = $this->user('api')?->clinic_id;

        return [
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('equipment', 'name')
                    ->ignore($ignoreId)
                    ->where('clinic_id', $clinicId)
                    ->whereNull('deleted_at'),
            ],
            'model' => ['nullable', 'string', 'max:255'],
            'serial_number' => ['nullable', 'string', 'max:255'],
            'room_id' => [
                'nullable',
                'uuid',
                Rule::exists('rooms', 'id')
                    ->where('clinic_id', $clinicId)
                    ->whereNull('deleted_at'),
            ],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'name' => ['description' => 'Nome do equipamento (único por clínica).', 'example' => 'Laser CO2'],
            'model' => ['description' => 'Modelo do equipamento.', 'example' => 'FraxPro 2000'],
            'serial_number' => ['description' => 'Número de série do equipamento.', 'example' => 'SN-123456'],
            'room_id' => ['description' => 'ID da sala onde o equipamento está alocado.', 'example' => null],
        ];
    }
}
