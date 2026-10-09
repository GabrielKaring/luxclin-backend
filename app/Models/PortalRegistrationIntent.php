<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasTenantScope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PortalRegistrationIntent extends Model
{
    use HasFactory, HasTenantScope, HasUuids;

    protected $fillable = [
        'clinic_id',
        'name',
        'email',
        'cpf',
        'phone',
        'token_hash',
        'expires_at',
    ];

    protected $hidden = [
        'cpf',
        'token_hash',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
        ];
    }
}
