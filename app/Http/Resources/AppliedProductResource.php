<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Item do vocabulário de produtos aplicados da clínica.
 *
 * @property array{name: string, uses: int} $resource
 */
class AppliedProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'name' => $this->resource['name'],
            'uses' => $this->resource['uses'],
        ];
    }
}
