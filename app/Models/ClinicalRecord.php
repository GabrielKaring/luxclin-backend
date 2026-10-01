<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ClinicalRecordStatus;
use App\Models\Concerns\HasTenantScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class ClinicalRecord extends Model
{
    use HasFactory, HasTenantScope, HasUuids, LogsActivity, SoftDeletes;

    protected $fillable = [
        'clinic_id',
        'appointment_id',
        'client_id',
        'professional_id',
        'notes',
        'skin_observations',
        'applied_products',
        'status',
        'finalized_at',
    ];

    protected function casts(): array
    {
        return [
            'skin_observations' => 'array',
            'applied_products' => 'array',
            'status' => ClinicalRecordStatus::class,
            'finalized_at' => 'datetime',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['notes', 'skin_observations', 'applied_products', 'status', 'finalized_at'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(User::class, 'client_id');
    }

    public function professional(): BelongsTo
    {
        return $this->belongsTo(User::class, 'professional_id');
    }

    public function photos(): HasMany
    {
        return $this->hasMany(ClinicalRecordPhoto::class);
    }

    public function addenda(): HasMany
    {
        return $this->hasMany(ClinicalRecordAddendum::class);
    }

    /**
     * @param  Builder<ClinicalRecord>  $query
     * @return Builder<ClinicalRecord>
     */
    public function scopeOfClientWithTrashed(Builder $query, string $clientId): Builder
    {
        return $query->withTrashed()->where('client_id', $clientId);
    }

    public function isFinalized(): bool
    {
        return $this->status === ClinicalRecordStatus::Finalized;
    }
}
