<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AgeBand;
use App\Models\Concerns\HasTenantScope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Coorte de quem fez o procedimento X numa clínica, numa data de corte e numa faixa etária
 * (ou no geral, com `age_band` nula), com as transições X→Y de um dia de atendimento para o
 * seguinte, a no máximo `horizon_days` dias.
 */
class ProcedureSequence extends Model
{
    use HasFactory, HasTenantScope, HasUuids;

    protected $table = 'ml_procedure_sequences';

    protected $fillable = [
        'clinic_id',
        'feature_date',
        'feature_version',
        'age_band',
        'procedure_id',
        'horizon_days',
        'cohort_size',
        'band_size',
        'next_procedures',
    ];

    protected function casts(): array
    {
        return [
            'feature_date' => 'immutable_date',
            'age_band' => AgeBand::class,
            'horizon_days' => 'integer',
            'cohort_size' => 'integer',
            'band_size' => 'integer',
            'next_procedures' => 'array',
        ];
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function procedure(): BelongsTo
    {
        return $this->belongsTo(Procedure::class);
    }
}
