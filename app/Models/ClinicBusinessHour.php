<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Weekday;
use App\Models\Concerns\HasTenantScope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Janela de funcionamento de um dia da semana da clínica.
 *
 * Dia fechado guarda `is_open` falso e horários nulos: a janela de um dia que
 * não é atendido não significa nada, e deixá-la preenchida convidaria alguém a
 * lê-la sem checar o `is_open`.
 */
class ClinicBusinessHour extends Model
{
    use HasTenantScope, HasUuids;

    protected $fillable = [
        'clinic_id',
        'weekday',
        'is_open',
        'opening_time',
        'closing_time',
    ];

    protected function casts(): array
    {
        return [
            'weekday' => Weekday::class,
            'is_open' => 'boolean',
        ];
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }
}
