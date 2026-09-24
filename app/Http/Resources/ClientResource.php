<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Support\Cpf;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ClientResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $fullAccess = $request->user()?->hasAnyRole(['admin', 'owner', 'receptionist']) ?? false;

        return [
            'id' => $this->id,
            'full_name' => $this->name,
            'cpf' => $fullAccess ? Cpf::format($this->cpf) : Cpf::partial($this->cpf),
            'phone' => $this->phone,
            'email' => $this->email,
            'birth_date' => $fullAccess ? $this->birth_date?->toDateString() : null,
            'age' => $this->birth_date?->age,
            'gender' => $this->gender,
            'notes' => $this->notes,
            'guardian_name' => $this->guardian_name,
            'guardian_cpf' => $fullAccess ? Cpf::format($this->guardian_cpf) : Cpf::partial($this->guardian_cpf),
            'is_active' => $this->is_active,
            'is_vip' => $this->is_vip,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
