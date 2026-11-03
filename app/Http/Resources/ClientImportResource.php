<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\Client\ClientImportState;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ClientImportResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var ClientImportState $state */
        $state = $this->resource;
        $import = $state->import;

        return [
            'id' => $import->id,
            'status' => $state->status->value,
            'progress' => [
                'processed' => $import->processed_rows,
                'total' => $import->total_rows,
            ],
            'columns' => $state->columns,
            'mapping' => (object) $import->mapping,
            'default_gender' => $import->default_gender?->value,
            'totals' => $import->totals,
            'result' => $import->result,
            'report_url' => $state->reportUrl,
            'created_at' => $import->created_at?->toISOString(),
            'expires_at' => $import->expires_at->toISOString(),
        ];
    }
}
