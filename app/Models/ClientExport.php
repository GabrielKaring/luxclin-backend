<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ClientExportStatus;
use App\Models\Concerns\HasTenantScope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClientExport extends Model
{
    use HasFactory, HasTenantScope, HasUuids;

    protected $fillable = [
        'clinic_id',
        'requested_by',
        'status',
        'full_identity',
        'disk',
        'path',
        'row_count',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => ClientExportStatus::class,
            'full_identity' => 'boolean',
            'row_count' => 'integer',
            'expires_at' => 'datetime',
        ];
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by')->withTrashed();
    }
}
