<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\DataSubjectRequest;
use Illuminate\Http\Request;

/**
 * @mixin DataSubjectRequest
 */
class ClinicDataSubjectRequestResource extends DataSubjectRequestResource
{
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'origin' => $this->origin->value,
            'registered_by' => $this->registered_by,
            'registered_by_name' => $this->registeredBy?->name,
            'channel' => $this->channel?->value,
            'notes' => $this->notes,
        ];
    }
}
