<?php

declare(strict_types=1);

namespace App\Models;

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
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'uses_commission' => 'boolean',
            'onboarding_step' => OnboardingStep::class,
            'onboarding_completed_at' => 'datetime',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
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
     *
     * Fica no evento do model, e não num serviço de criação, porque não existe
     * um único ponto de entrada: clínica nasce por seeder, por factory e, quando
     * o provisionamento existir, por ele. Uma clínica sem grade não tem
     * calendário, então a garantia precisa valer para todas as origens.
     */
    protected static function booted(): void
    {
        static::created(function (Clinic $clinic): void {
            // Recarrega antes de ler a janela: quem cria a clínica sem informar
            // horário fica com o atributo vazio em memória, porque o valor veio
            // do default da coluna e o Eloquent não relê o registro inserido.
            $clinic->refresh();

            app(ClinicBusinessHourRepositoryInterface::class)->seedForClinic(
                $clinic->id,
                $clinic->opening_time,
                $clinic->closing_time,
            );
        });
    }
}
