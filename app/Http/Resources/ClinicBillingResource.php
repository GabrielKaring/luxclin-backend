<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ClinicBillingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'can_manage' => $this->canManage,
            'contact_name' => $this->contactName,
        ];
    }
}
