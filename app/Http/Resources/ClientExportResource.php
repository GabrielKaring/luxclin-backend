<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\Client\ClientExportState;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ClientExportResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var ClientExportState $state */
        $state = $this->resource;

        return [
            'id' => $state->export->id,
            'status' => $state->status->value,
            'row_count' => $state->export->row_count,
            'created_at' => $state->export->created_at?->toISOString(),
            'expires_at' => $state->export->expires_at->toISOString(),
            'download_url' => $state->downloadUrl,
        ];
    }
}
