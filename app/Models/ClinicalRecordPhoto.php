<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ClinicalRecordPhotoType;
use App\Models\Concerns\HasTenantScope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class ClinicalRecordPhoto extends Model
{
    use HasFactory, HasTenantScope, HasUuids, LogsActivity;

    protected $fillable = [
        'clinic_id',
        'clinical_record_id',
        'type',
        'disk',
        'path',
        'thumbnail_path',
        'original_name',
        'mime_type',
        'size',
    ];

    protected function casts(): array
    {
        return [
            'type' => ClinicalRecordPhotoType::class,
            'size' => 'integer',
        ];
    }

    /**
     * Auditoria LGPD: registra a inclusão/remoção de imagens clínicas
     * (dado sensível de saúde), sem duplicar o binário.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['clinical_record_id', 'type', 'original_name'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    public function clinicalRecord(): BelongsTo
    {
        return $this->belongsTo(ClinicalRecord::class);
    }
}
