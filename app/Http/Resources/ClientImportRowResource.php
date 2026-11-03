<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\ClientImportRow;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ClientImportRowResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var ClientImportRow $row */
        $row = $this->resource;

        return [
            'line' => $row->line,
            'status' => $row->status->value,
            'values' => $row->values,
            'errors' => $row->errors,
            'warnings' => $row->warnings,
        ];
    }
}
