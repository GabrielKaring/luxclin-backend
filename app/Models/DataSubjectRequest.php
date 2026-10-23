<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DataSubjectRequestChannel;
use App\Enums\DataSubjectRequestOrigin;
use App\Enums\DataSubjectRequestStatus;
use App\Enums\DataSubjectRequestType;
use App\Models\Concerns\HasTenantScope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Solicitação do titular (LGPD) sobre os próprios prontuários: exportação
 * (portabilidade) ou exclusão. O titular registra, ou a clínica em nome dele;
 * quem tem privacy.manage executa.
 */
class DataSubjectRequest extends Model
{
    use HasFactory, HasTenantScope, HasUuids, LogsActivity;

    protected $fillable = [
        'clinic_id',
        'client_id',
        'type',
        'status',
        'executed_by',
        'executed_at',
        'origin',
        'registered_by',
        'channel',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'type' => DataSubjectRequestType::class,
            'status' => DataSubjectRequestStatus::class,
            'executed_at' => 'datetime',
            'origin' => DataSubjectRequestOrigin::class,
            'channel' => DataSubjectRequestChannel::class,
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(User::class, 'client_id')->withTrashed();
    }

    public function executedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'executed_by')->withTrashed();
    }

    public function registeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registered_by')->withTrashed();
    }

    public function isCompleted(): bool
    {
        return $this->status === DataSubjectRequestStatus::Completed;
    }
}
