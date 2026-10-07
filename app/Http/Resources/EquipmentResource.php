<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EquipmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'model' => $this->model,
            'serial_number' => $this->serial_number,
            'is_active' => $this->is_active,
            'room_id' => $this->room_id,
            'room' => $this->whenLoaded('room', fn () => new RoomResource($this->room)),
            'sessions_count' => $this->whenCounted('sessions'),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
