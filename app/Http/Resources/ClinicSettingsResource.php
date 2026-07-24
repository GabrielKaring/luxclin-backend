<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ClinicSettingsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'timezone' => $this->timezone,
            'opening_time' => substr((string) $this->opening_time, 0, 5),
            'closing_time' => substr((string) $this->closing_time, 0, 5),
        ];
    }
}
