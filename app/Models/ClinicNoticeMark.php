<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ClinicNotice;
use App\Models\Concerns\HasTenantScope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ClinicNoticeMark extends Model
{
    use HasTenantScope, HasUuids;

    protected $fillable = [
        'clinic_id',
        'notice',
        'cycle_key',
        'recipients',
        'sent_to_admin',
        'sent_at',
        'payload',
        'attempts',
        'last_attempt_at',
        'abandoned_at',
    ];

    protected function casts(): array
    {
        return [
            'notice' => ClinicNotice::class,
            'recipients' => 'integer',
            'sent_to_admin' => 'boolean',
            'sent_at' => 'datetime',
            'payload' => 'array',
            'attempts' => 'integer',
            'last_attempt_at' => 'datetime',
            'abandoned_at' => 'datetime',
        ];
    }
}
