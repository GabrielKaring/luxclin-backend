<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ClientImportRowStatus;
use App\Models\Concerns\HasTenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ClientImportRow extends Model
{
    use HasFactory, HasTenantScope;

    protected $fillable = [
        'client_import_id',
        'clinic_id',
        'line',
        'values',
        'cpf',
        'payload',
        'status',
        'errors',
        'warnings',
        'client_id',
    ];

    protected function casts(): array
    {
        return [
            'line' => 'integer',
            'values' => 'array',
            'payload' => 'array',
            'status' => ClientImportRowStatus::class,
            'errors' => 'array',
            'warnings' => 'array',
        ];
    }
}
