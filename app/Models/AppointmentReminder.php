<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AppointmentReminderReason;
use App\Enums\AppointmentReminderStatus;
use App\Models\Concerns\HasTenantScope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AppointmentReminder extends Model
{
    use HasFactory, HasTenantScope, HasUuids;

    protected $fillable = [
        'clinic_id',
        'appointment_id',
        'status',
        'reason',
        'token_hash',
        'sent_at',
    ];

    protected $hidden = [
        'token_hash',
    ];

    protected function casts(): array
    {
        return [
            'status' => AppointmentReminderStatus::class,
            'reason' => AppointmentReminderReason::class,
            'sent_at' => 'datetime',
        ];
    }
}
