<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasTenantScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Appointment extends Model
{
    use HasFactory, HasTenantScope, HasUuids, LogsActivity, SoftDeletes;

    public const STATUS_PENDING = 'pending';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_NO_SHOW = 'no_show';

    /** Todos os estados válidos de um agendamento. */
    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_CONFIRMED,
        self::STATUS_IN_PROGRESS,
        self::STATUS_COMPLETED,
        self::STATUS_CANCELLED,
        self::STATUS_NO_SHOW,
    ];

    /** Estados em que o agendamento ainda pode ser cancelado ou iniciar atendimento. */
    public const EDITABLE_STATUSES = [self::STATUS_PENDING, self::STATUS_CONFIRMED];

    protected $fillable = [
        'clinic_id',
        'client_id',
        'professional_id',
        'procedure_id',
        'room_id',
        'equipment_id',
        'starts_at',
        'ends_at',
        'status',
        'price',
        'notes',
        'cancelled_at',
        'cancellation_reason',
        'late_cancellation',
    ];

    protected function casts(): array
    {
        return [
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
            ->logOnly(['status', 'starts_at', 'ends_at', 'professional_id', 'cancelled_at'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(User::class, 'client_id');
    }

    public function professional(): BelongsTo
    {
        return $this->belongsTo(User::class, 'professional_id');
    }

    public function procedure(): BelongsTo
    {
        return $this->belongsTo(Procedure::class);
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function equipment(): BelongsTo
    {
        return $this->belongsTo(Equipment::class);
    }

    public function commission(): HasOne
    {
        return $this->hasOne(Commission::class);
    }

    public function records(): HasMany
    {
        return $this->hasMany(ClinicalRecord::class);
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }

    /**
     * RN01 (US-BE-008): o prontuário só pode ser aberto quando o atendimento
     * está em andamento ou concluído.
     */
    public function allowsClinicalRecord(): bool
    {
        return in_array($this->status, [self::STATUS_IN_PROGRESS, self::STATUS_COMPLETED], true);
    }

    public function isCancellable(): bool
    {
        return in_array($this->status, self::EDITABLE_STATUSES, true);
    }

    public function isCheckInable(): bool
    {
        // O check-in compartilha a mesma pré-condição do cancelamento: o
        // agendamento precisa estar pendente ou confirmado.
        return $this->isCancellable();
    }

    /**
     * Restringe a query aos agendamentos que se sobrepõem ao intervalo
     * semiaberto [start, end): colidem quando starts_at < end e ends_at > start.
     *
     * @param  Builder<Appointment>  $query
     * @return Builder<Appointment>
     */
    public function scopeOverlapping(Builder $query, Carbon $start, Carbon $end): Builder
    {
        return $query
            ->where('starts_at', '<', $end)
            ->where('ends_at', '>', $start);
    }

    /**
     * Indica se este agendamento se sobrepõe ao intervalo semiaberto [start, end).
     */
    public function overlaps(Carbon $start, Carbon $end): bool
    {
        return $this->starts_at->lt($end) && $this->ends_at->gt($start);
    }
}
