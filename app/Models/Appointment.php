<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AppointmentStatus;
use App\Models\Concerns\HasTenantScope;
use App\Models\Concerns\OccupiesInterval;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Appointment extends Model
{
    use HasFactory, HasTenantScope, HasUuids, LogsActivity, OccupiesInterval, SoftDeletes;

    protected $fillable = [
        'clinic_id',
        'client_id',
        'professional_id',
        'procedure_id',
        'room_id',
        'starts_at',
        'ends_at',
        'status',
        'price',
        'notes',
        'review_reason',
        'cancelled_at',
        'cancellation_reason',
        'late_cancellation',
    ];

    /**
     * Remover e restaurar não passam pelo repositório, mas mudam a ocupação que
     * a constraint dos equipamentos lê.
     */
    protected static function booted(): void
    {
        $refresh = static fn (self $appointment) => app(AppointmentRepositoryInterface::class)->refreshEquipmentReservation($appointment);

        static::deleted($refresh);
        static::restored($refresh);
    }

    protected function casts(): array
    {
        return [
            'status' => AppointmentStatus::class,
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'price' => 'decimal:2',
            'late_cancellation' => 'boolean',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'status',
                'starts_at',
                'ends_at',
                'professional_id',
                'procedure_id',
                'room_id',
                'price',
                'review_reason',
                'cancelled_at',
                'cancellation_reason',
                'late_cancellation',
            ])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(User::class, 'client_id')->withTrashed();
    }

    public function professional(): BelongsTo
    {
        return $this->belongsTo(User::class, 'professional_id')->withTrashed();
    }

    /**
     * O agendamento é histórico: quer o recurso que foi usado, tenha o catálogo
     * excluído depois ou não. Sem withTrashed a relação volta nula e quem lê a
     * propriedade em seguida estoura.
     */
    public function procedure(): BelongsTo
    {
        return $this->belongsTo(Procedure::class)->withTrashed();
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class)->withTrashed();
    }

    public function equipment(): BelongsToMany
    {
        return $this->belongsToMany(Equipment::class, 'appointment_equipment')
            ->withTrashed()
            ->orderBy('equipment.id');
    }

    public function commission(): HasOne
    {
        return $this->hasOne(Commission::class);
    }

    public function reminder(): HasOne
    {
        return $this->hasOne(AppointmentReminder::class);
    }

    public function records(): HasMany
    {
        return $this->hasMany(ClinicalRecord::class);
    }

    public function isCompleted(): bool
    {
        return $this->status === AppointmentStatus::Completed;
    }

    public function allowsClinicalRecord(): bool
    {
        return $this->status->allowsClinicalRecord();
    }

    public function isUnderReview(): bool
    {
        return $this->review_reason !== null;
    }

    public function isCancellable(): bool
    {
        return $this->status->isCancellable();
    }

    public function isConfirmable(): bool
    {
        return $this->status->isConfirmable();
    }

    public function isCheckInable(): bool
    {
        return $this->status->isCheckInable();
    }

    public function isMissable(): bool
    {
        return $this->status->isMissable();
    }
}
