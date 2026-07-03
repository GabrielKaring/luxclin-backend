<?php

declare(strict_types=1);

namespace App\Http\Requests\Resource\Concerns;

use Illuminate\Validation\Rule;

trait InteractsWithRoomRules
{
    /**
     * Regras de validação compartilhadas entre criação e atualização de salas.
     *
     * @return array<string, mixed>
     */
    protected function roomRules(?string $ignoreId = null): array
    {
        $clinicId = $this->user('api')?->clinic_id;

        return [
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('rooms', 'name')
                    ->ignore($ignoreId)
                    ->where('clinic_id', $clinicId)
                    ->whereNull('deleted_at'),
            ],
            'capacity' => ['required', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'name' => ['description' => 'Nome da sala (único por clínica).', 'example' => 'Sala 1'],
            'capacity' => ['description' => 'Capacidade máxima de pessoas na sala.', 'example' => 4],
        ];
    }
}
