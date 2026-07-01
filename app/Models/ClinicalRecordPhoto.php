<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClinicalRecordPhoto extends Model
{
    use HasFactory, HasUuids;

    public const TYPE_BEFORE = 'before';

    public const TYPE_AFTER = 'after';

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
            'size' => 'integer',
        ];
    }

    public function clinicalRecord(): BelongsTo
    {
        return $this->belongsTo(ClinicalRecord::class);
    }
}
