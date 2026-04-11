<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * Aplica automaticamente o escopo de tenant (clinic_id) em todas as queries.
 *
 * Todo Model de negócio deve usar esta trait para garantir isolamento multi-tenant.
 * O escopo é aplicado apenas quando há um usuário autenticado com clinic_id.
 */
trait HasTenantScope
{
    public static function bootHasTenantScope(): void
    {
        static::addGlobalScope('tenant', function (Builder $query): void {
            $user = Auth::guard('api')->user();

            if ($user?->clinic_id) {
                $query->where(
                    (new static())->getTable() . '.clinic_id',
                    $user->clinic_id
                );
            }
        });

        static::creating(function ($model): void {
            $user = Auth::guard('api')->user();

            if ($user?->clinic_id && empty($model->clinic_id)) {
                $model->clinic_id = $user->clinic_id;
            }
        });
    }
}
