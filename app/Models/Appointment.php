<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AppointmentStatus;
use App\Models\Concerns\HasTenantScope;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Appointment extends Model
{
    use HasFactory, HasTenantScope, HasUuids, LogsActivity, SoftDeletes;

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
        'review_reason',
        'cancelled_at',
        'cancellation_reason',
        'late_cancellation',
    ];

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
                'equipment_id',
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
        return $this->belongsTo(User::class, 'client_id');
    }

    public function professional(): BelongsTo
    {
        return $this->belongsTo(User::class, 'professional_id');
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

    public function equipment(): BelongsTo
    {
        return $this->belongsTo(Equipment::class)->withTrashed();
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
        return $this->status === AppointmentStatus::Completed;
    }

    /**
     * O prontuário só pode ser aberto quando o atendimento está em andamento ou
     * concluído.
     */
    public function allowsClinicalRecord(): bool
    {
        return $this->status->allowsClinicalRecord();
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

    /**
     * Restringe a query aos agendamentos que se sobrepõem ao intervalo
     * semiaberto [start, end): colidem quando starts_at < end e ends_at > start.
     *
     * @param  Builder<Appointment>  $query
     * @return Builder<Appointment>
     */
    public function scopeOverlapping(Builder $query, CarbonInterface $start, CarbonInterface $end): Builder
    {
        return $query
            ->where('starts_at', '<', $end)
            ->where('ends_at', '>', $start);
    }

    /**
     * Indica se este agendamento se sobrepõe ao intervalo semiaberto [start, end).
     */
    public function overlaps(CarbonInterface $start, CarbonInterface $end): bool
    {
        return $this->starts_at->lt($end) && $this->ends_at->gt($start);
    }
}
