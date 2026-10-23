<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasTenantScope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class ClinicalRecordAddendum extends Model
{
    use HasFactory, HasTenantScope, HasUuids, LogsActivity;

    protected $table = 'clinical_record_addenda';

    protected $fillable = [
        'clinic_id',
        'clinical_record_id',
        'author_id',
        'notes',
    ];

    /**
     * Auditoria LGPD: registra a autoria e o prontuário do adendo clínico.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['clinical_record_id', 'author_id'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    public function clinicalRecord(): BelongsTo
    {
        return $this->belongsTo(ClinicalRecord::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id')->withTrashed();
    }
}
