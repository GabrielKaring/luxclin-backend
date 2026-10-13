<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BillingInterval;
use App\Enums\CancellationReason;
use App\Enums\PlanCode;
use App\Enums\SubscriptionSource;
use App\Enums\SubscriptionStatus;
use App\Models\Concerns\HasTenantScope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ClinicSubscription extends Model
{
    use HasFactory, HasTenantScope, HasUuids;

    protected $fillable = [
        'clinic_id',
        'plan',
        'interval',
        'source',
        'status',
        'billing_price_id',
        'amount_cents',
        'current_period_start',
        'current_period_end',
        'scheduled_plan',
        'scheduled_interval',
        'scheduled_change_at',
        'canceled_at',
        'ended_at',
        'gateway_subscription_id',
        'gateway_customer_id',
        'gateway_plan_change_price_id',
        'gateway_plan_change_id',
        'gateway_anchored_at',
        'canceled_by_user_id',
        'cancellation_reason',
        'cancellation_comment',
        'gateway_cancel_reason',
    ];

    protected function casts(): array
    {
        return [
            'plan' => PlanCode::class,
            'interval' => BillingInterval::class,
            'source' => SubscriptionSource::class,
            'status' => SubscriptionStatus::class,
            'amount_cents' => 'integer',
            'current_period_start' => 'datetime',
            'current_period_end' => 'datetime',
            'scheduled_plan' => PlanCode::class,
            'scheduled_interval' => BillingInterval::class,
            'scheduled_change_at' => 'datetime',
            'canceled_at' => 'datetime',
            'ended_at' => 'datetime',
            'gateway_anchored_at' => 'datetime',
            'cancellation_reason' => CancellationReason::class,
        ];
    }
}
