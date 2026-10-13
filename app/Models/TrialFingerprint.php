<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TrialFingerprintKind;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class TrialFingerprint extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = [
        'kind',
        'digest',
        'origin_clinic_id',
    ];

    protected function casts(): array
    {
        return [
            'kind' => TrialFingerprintKind::class,
            'created_at' => 'datetime',
        ];
    }
}
