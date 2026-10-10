<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\PlanModule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ClinicPlanResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'code' => $this->code->value,
            'interval' => $this->interval?->value,
            'source' => $this->source?->value,
            'modules' => array_map(fn (PlanModule $module): string => $module->value, $this->modules),
            'founder' => $this->founder,
            'scheduled_change' => $this->scheduledChange === null ? null : [
                'plan' => $this->scheduledChange->plan->value,
                'interval' => $this->scheduledChange->interval?->value,
                'effective_at' => $this->scheduledChange->effectiveAt->toISOString(),
            ],
            'recommended' => $this->recommended?->value,
        ];
    }
}
