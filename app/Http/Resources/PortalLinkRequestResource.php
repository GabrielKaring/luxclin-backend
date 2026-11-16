<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\PortalLinkRequest;
use App\Support\Cpf;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PortalLinkRequest
 */
class PortalLinkRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $fullAccess = $request->user()?->seesFullPatientIdentity() ?? false;

        return [
            'id' => $this->id,
            'status' => $this->status->value,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'client' => [
                'id' => $this->client_id,
                'name' => $this->client->name,
                'cpf' => $fullAccess ? Cpf::format($this->client->cpf) : Cpf::partial($this->client->cpf),
            ],
            'created_at' => $this->created_at?->toISOString(),
            'decided_at' => $this->decided_at?->toISOString(),
            'decided_by_name' => $this->decidedBy?->name,
        ];
    }
}
