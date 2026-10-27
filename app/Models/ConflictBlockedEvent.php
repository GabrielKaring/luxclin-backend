<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ConflictBlockedOperation;
use App\Enums\ResourceConflictKind;
use App\Models\Concerns\HasTenantScope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ConflictBlockedEvent extends Model
{
    use HasFactory, HasTenantScope, HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = [
        'clinic_id',
        'actor_id',
        'operation',
        'kind',
        'resource_id',
        'requested_starts_at',
    ];

    protected function casts(): array
    {
        return [
            'operation' => ConflictBlockedOperation::class,
            'kind' => ResourceConflictKind::class,
            'requested_starts_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
