<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ClientImportStatus;
use App\Enums\Gender;
use App\Models\Concerns\HasTenantScope;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClientImport extends Model
{
    use HasFactory, HasTenantScope, HasUuids;

    protected $fillable = [
        'clinic_id',
        'requested_by',
        'status',
        'disk',
        'header',
        'mapping',
        'default_gender',
        'total_rows',
        'processed_rows',
        'analysis_generation',
        'import_generation',
        'totals',
        'result',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => ClientImportStatus::class,
            'header' => 'array',
            'mapping' => 'array',
            'default_gender' => Gender::class,
            'total_rows' => 'integer',
            'processed_rows' => 'integer',
            'analysis_generation' => 'integer',
            'import_generation' => 'integer',
            'totals' => 'array',
            'result' => 'array',
            'expires_at' => 'datetime',
        ];
    }

    public function isExpiredAt(CarbonInterface $moment): bool
    {
        return $this->expires_at->lte($moment);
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
