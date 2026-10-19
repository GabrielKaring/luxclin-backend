<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ScheduledPlanChangeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'plan' => $this->plan->value,
            'interval' => $this->interval?->value,
            'effective_at' => $this->effectiveAt->toISOString(),
        ];
    }
}
