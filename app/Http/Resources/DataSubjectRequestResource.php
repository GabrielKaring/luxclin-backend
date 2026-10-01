<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\DataSubjectRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DataSubjectRequest
 */
class DataSubjectRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'client_id' => $this->client_id,
            'type' => $this->type->value,
            'status' => $this->status->value,
            'executed_by' => $this->executed_by,
            'executed_by_name' => $this->executedBy?->name,
            'executed_at' => $this->executed_at?->toISOString(),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
