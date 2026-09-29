<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\ProfessionalAbsence;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ProfessionalAbsence
 */
class ProfessionalAbsenceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'starts_at' => $this->starts_at?->toISOString(),
            'ends_at' => $this->ends_at?->toISOString(),
            'reason' => $this->reason,
        ];
    }
}
