<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasTenantScope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class BillingRefusedRenewal extends Model
{
    use HasTenantScope, HasUuids;

    protected $fillable = [
        'clinic_id',
        'clinic_subscription_id',
        'gateway_checkout_id',
    ];
}
