<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\ClinicalRecordPhoto;
use App\Support\ClinicalPhotoUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ClinicalRecordPhoto
 */
class ClinicalRecordPhotoResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type->value,
            'url' => ClinicalPhotoUrl::full($this->resource),
            'thumbnail_url' => ClinicalPhotoUrl::thumbnail($this->resource),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
