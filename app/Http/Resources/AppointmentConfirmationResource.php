<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\Appointment\AppointmentConfirmationData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property AppointmentConfirmationData $resource
 */
class AppointmentConfirmationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'status' => $this->resource->status->value,
            'starts_at' => $this->resource->startsAt->setTimezone($this->resource->timezone)->toIso8601String(),
            'timezone' => $this->resource->timezone,
            'clinic' => ['name' => $this->resource->clinicName],
            'already_confirmed' => $this->when($this->resource->alreadyConfirmed !== null, $this->resource->alreadyConfirmed),
        ];
    }
}
