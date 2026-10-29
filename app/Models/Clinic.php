<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ClinicAccessStatus;
use App\Enums\OnboardingStep;
use App\Repositories\Contracts\ClinicBusinessHourRepositoryInterface;
use Database\Factories\ClinicFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Clinic extends Model
{
    /** @use HasFactory<ClinicFactory> */
    use HasFactory, HasUuids, LogsActivity, SoftDeletes;

    protected $fillable = [
        'name',
        'legal_name',
        'document',
        'email',
        'phone',
        'zip_code',
        'street',
        'number',
        'complement',
        'district',
        'city',
        'state',
        'timezone',
        'opening_time',
        'closing_time',
        'uses_commission',
        'notify_appointment_reminder',
        'notify_appointment_confirmation',
        'notify_schedule_review',
        'is_active',
        'onboarding_step',
        'onboarding_completed_at',
        'access_status',
        'trial_ends_at',
        'trial_deletion_warned_at',
        'terms_version',
        'terms_accepted_at',
        'terms_accepted_ip',
        'founder_pricing',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'uses_commission' => 'boolean',
            'notify_appointment_reminder' => 'boolean',
            'notify_appointment_confirmation' => 'boolean',
            'notify_schedule_review' => 'boolean',
            'onboarding_step' => OnboardingStep::class,
            'onboarding_completed_at' => 'datetime',
            'access_status' => ClinicAccessStatus::class,
            'trial_ends_at' => 'datetime',
            'trial_deletion_warned_at' => 'datetime',
            'clinic_settings_confirmed_at' => 'datetime',
            'setup_guide_completed_at' => 'datetime',
            'terms_accepted_at' => 'datetime',
            'founder_pricing' => 'boolean',
            'financial_module_since' => 'datetime',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logExcept(['terms_accepted_ip'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function businessHours(): HasMany
    {
        return $this->hasMany(ClinicBusinessHour::class);
    }

    /**
     * Semeia a grade semanal no nascimento da clínica.
     */
    protected static function booted(): void
    {
        static::created(function (Clinic $clinic): void {
            $clinic->refresh();

            app(ClinicBusinessHourRepositoryInterface::class)->seedForClinic(
                $clinic->id,
                $clinic->opening_time,
                $clinic->closing_time,
            );
        });
    }
}
