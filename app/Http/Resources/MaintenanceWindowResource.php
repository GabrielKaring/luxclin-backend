<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\ClinicResourceType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MaintenanceWindowResource extends JsonResource
{
    private ?int $flaggedForReview = null;

    public function withFlaggedForReview(int $flagged): self
    {
        $this->flaggedForReview = $flagged;

        return $this;
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'resource' => [
                'type' => ClinicResourceType::fromModelClass($this->maintainable_type)->value,
                'id' => $this->maintainable_id,
                'name' => $this->whenLoaded('maintainable', fn (): ?string => $this->maintainable?->name),
            ],
            'starts_at' => $this->starts_at?->toISOString(),
            'ends_at' => $this->ends_at?->toISOString(),
            'notes' => $this->notes,
            'created_at' => $this->created_at?->toISOString(),
            ...($this->flaggedForReview === null ? [] : ['flagged_for_review' => $this->flaggedForReview]),
        ];
    }
}
