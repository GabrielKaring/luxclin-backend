<?php

declare(strict_types=1);

namespace App\Http\Requests\Resource\Concerns;

use App\Repositories\Contracts\RoomRepositoryInterface;
use App\Rules\UniqueNameInClinic;

trait InteractsWithRoomRules
{
    /**
     * Regras de validação compartilhadas entre criação e atualização de salas.
     *
     * @return array<string, mixed>
     */
    protected function roomRules(?string $ignoreId = null): array
    {
        return [
            'name' => [
                'required',
                'string',
                'max:255',
                new UniqueNameInClinic(RoomRepositoryInterface::class, $ignoreId),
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
