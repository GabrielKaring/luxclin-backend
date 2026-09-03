<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CommissionStatus;
use App\Enums\CommissionType;
use App\Models\Concerns\HasTenantScope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Commission extends Model
{
    use HasFactory, HasTenantScope, HasUuids, LogsActivity;

    protected $fillable = [
        'clinic_id',
        'appointment_id',
        'professional_id',
        'procedure_id',
        'commission_type',
        'commission_value',
        'price',
        'amount',
        'period',
        'status',
        'paid_at',
    ];

    protected function casts(): array
    {
        return [
            'commission_type' => CommissionType::class,
            'status' => CommissionStatus::class,
            'commission_value' => 'decimal:2',
            'price' => 'decimal:2',
            'amount' => 'decimal:2',
            'paid_at' => 'datetime',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'commission_type',
                'commission_value',
                'price',
                'amount',
                'status',
                'paid_at',
            ])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }

    public function professional(): BelongsTo
    {
        return $this->belongsTo(User::class, 'professional_id');
    }

    public function procedure(): BelongsTo
    {
        return $this->belongsTo(Procedure::class);
    }

    public function isPaid(): bool
    {
        return $this->status === CommissionStatus::Paid;
    }
}
