<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BillingInterval;
use App\Enums\CheckoutPurpose;
use App\Enums\CheckoutStatus;
use App\Enums\PlanCode;
use App\Models\Concerns\HasTenantScope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BillingCheckout extends Model
{
    use HasFactory, HasTenantScope, HasUuids;

    protected $fillable = [
        'clinic_id',
        'billing_price_id',
        'plan',
        'interval',
        'purpose',
        'status',
        'amount_cents',
        'gateway_checkout_id',
        'gateway_customer_id',
        'url',
        'discarded_at',
        'clinic_subscription_id',
        'gateway_product_id',
        'subscription_period_end',
    ];

    protected function casts(): array
    {
        return [
            'plan' => PlanCode::class,
            'interval' => BillingInterval::class,
            'purpose' => CheckoutPurpose::class,
            'status' => CheckoutStatus::class,
            'amount_cents' => 'integer',
            'discarded_at' => 'datetime',
            'subscription_period_end' => 'datetime',
        ];
    }
}
