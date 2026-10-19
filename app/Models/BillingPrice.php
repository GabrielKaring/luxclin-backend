<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BillingInterval;
use App\Enums\PlanCode;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BillingPrice extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'plan',
        'interval',
        'amount_cents',
        'founder',
        'external_id',
        'gateway_product_id',
        'active',
    ];

    protected function casts(): array
    {
        return [
            'plan' => PlanCode::class,
            'interval' => BillingInterval::class,
            'amount_cents' => 'integer',
            'founder' => 'boolean',
            'active' => 'boolean',
        ];
    }
}
