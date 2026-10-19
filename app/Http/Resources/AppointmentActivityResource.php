<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\Dashboard\AppointmentActivityEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AppointmentActivityResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var AppointmentActivityEntry $entry */
        $entry = $this->resource;

        return [
            'id' => $entry->id,
            'occurred_at' => $entry->occurredAt->toISOString(),
            'actor' => [
                'kind' => $entry->actorKind->value,
                'name' => $entry->actorName,
            ],
            'action' => $entry->action->value,
            'appointment' => [
                'id' => $entry->appointmentId,
                'starts_at' => $entry->appointmentStartsAt->toISOString(),
                'client_name' => $entry->clientName,
                'procedure_name' => $entry->procedureName,
            ],
        ];
    }
}
