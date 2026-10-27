<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\Clinical\FinalizedRecord;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FinalizedClinicalRecordResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var FinalizedRecord $finalized */
        $finalized = $this->resource;
        $commission = $finalized->commission;

        return [
            ...(new ClinicalRecordResource($finalized->record))->resolve($request),
            'commission' => $commission === null ? null : [
                'professional' => [
                    'id' => $commission->professionalId,
                    'name' => $commission->professionalName,
                ],
                'amount' => $commission->amount,
            ],
        ];
    }
}
