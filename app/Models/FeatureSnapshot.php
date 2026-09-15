<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasTenantScope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FeatureSnapshot extends Model
{
    use HasFactory, HasTenantScope, HasUuids;

    protected $table = 'ml_feature_snapshots';

    protected $fillable = [
        'clinic_id',
        'client_id',
        'feature_date',
        'feature_version',
        'history_days',
        'feature_values',
    ];

    protected function casts(): array
    {
        return [
            'feature_date' => 'immutable_date',
            'history_days' => 'integer',
            'feature_values' => 'array',
        ];
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(User::class, 'client_id');
    }
}
