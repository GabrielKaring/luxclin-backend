<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FeatureSnapshotResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        return [
            'tenant_id' => $this->clinic_id,
            'client_id' => $this->client_id,
            'feature_date' => $this->feature_date->toDateString(),
            'feature_version' => $this->feature_version,
            'history_days' => $this->history_days,
            'values' => (object) ($this->feature_values ?? []),
        ];
    }
}
