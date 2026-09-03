<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * Aplica automaticamente o escopo de tenant (clinic_id) em todas as queries.
 *
 * Todo Model de negócio deve usar esta trait para garantir isolamento multi-tenant.
 *
 * A distinção que sustenta a trait é entre **não haver usuário autenticado** e **haver um usuário
 * sem clínica**. Requisição sem autenticação é contexto legítimo e frequente — a URL assinada da
 * foto clínica, serviços disparados por evento, seeders, comandos — e ali o escopo não se aplica,
 * porque não há clínica de referência para aplicar. Já um usuário autenticado sem `clinic_id` é
 * uma conta que não pertence a clínica nenhuma: ela não enxerga nada e não grava nada, em vez de
 * enxergar tudo.
 */
trait HasTenantScope
{
    public static function bootHasTenantScope(): void
    {
        static::addGlobalScope('tenant', function (Builder $query): void {
            $user = Auth::guard('api')->user();

            if ($user === null) {
                return;
            }

            $table = (new static)->getTable();

            if ($user->clinic_id === null) {
                $query->whereIn($table.'.clinic_id', []);

                return;
            }

            $query->where($table.'.clinic_id', $user->clinic_id);
        });

        static::creating(function ($model): void {
            $user = Auth::guard('api')->user();

            if ($user === null) {
                return;
            }

            if ($user->clinic_id === null) {
                throw new AuthorizationException(
                    'Usuário sem clínica não pode criar registros de clínica.'
                );
            }

            if (empty($model->clinic_id)) {
                $model->clinic_id = $user->clinic_id;
            }
        });
    }
}
