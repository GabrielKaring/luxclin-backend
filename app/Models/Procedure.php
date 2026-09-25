<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CommissionType;
use App\Enums\ProcedureCategory;
use App\Models\Concerns\HasTenantScope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Procedure extends Model
{
    use HasFactory, HasTenantScope, HasUuids, LogsActivity, SoftDeletes;

    protected $fillable = [
        'clinic_id',
        'name',
        'description',
        'category',
        'duration_minutes',
        'price',
        'commission_type',
        'commission_value',
        'available_online',
        'room_required',
        'is_active',
        'equipment_id',
        'min_age',
        'max_age',
    ];

    protected function casts(): array
    {
        return [
            'commission_type' => CommissionType::class,
            'category' => ProcedureCategory::class,
            'price' => 'decimal:2',
            'commission_value' => 'decimal:2',
            'available_online' => 'boolean',
            'room_required' => 'boolean',
            'is_active' => 'boolean',
            'min_age' => 'integer',
            'max_age' => 'integer',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function equipment(): BelongsToMany
    {
        return $this->belongsToMany(Equipment::class, 'procedure_equipment');
    }

    public function professionals(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'procedure_professional');
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }

    public function commissions(): HasMany
    {
        return $this->hasMany(Commission::class);
    }
}
