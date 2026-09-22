<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Support\ClientDocumentUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ClientDocumentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'category' => $this->category->value,
            'category_label' => $this->category->label(),
            'mime_type' => $this->mime_type,
            'size' => $this->size,
            'url' => ClientDocumentUrl::signed($this->resource),
            'uploaded_by' => $this->uploader === null ? null : [
                'id' => $this->uploader->id,
                'name' => $this->uploader->name,
            ],
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
