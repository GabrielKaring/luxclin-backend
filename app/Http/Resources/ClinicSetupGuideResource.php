<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Services\Clinic\ClinicSetupGuide;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ClinicSetupGuide
 */
class ClinicSetupGuideResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'completed_at' => $this->completedAt?->toISOString(),
            'steps' => array_map(
                fn (array $step): array => ['key' => $step['step']->value, 'completed' => $step['completed']],
                $this->steps,
            ),
        ];
    }
}
