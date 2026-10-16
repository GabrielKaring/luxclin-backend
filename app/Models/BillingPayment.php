<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Enums\PaymentReversal;
use App\Models\Concerns\HasTenantScope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BillingPayment extends Model
{
    use HasFactory, HasTenantScope, HasUuids;

    protected $fillable = [
        'clinic_id',
        'clinic_subscription_id',
        'billing_checkout_id',
        'billing_price_id',
        'gateway_checkout_id',
        'gateway_payment_id',
        'amount_cents',
        'method',
        'receipt_url',
        'paid_at',
        'reversal',
        'reversed_at',
    ];

    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'method' => PaymentMethod::class,
            'paid_at' => 'datetime',
            'reversal' => PaymentReversal::class,
            'reversed_at' => 'datetime',
        ];
    }
}
