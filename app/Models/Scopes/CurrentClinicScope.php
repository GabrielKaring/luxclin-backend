<?php

declare(strict_types=1);

namespace App\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

/**
 * Restringe a consulta à clínica do usuário autenticado no guard `api`. Sem usuário não há clínica
 * de referência e nada é filtrado; usuário sem clínica não enxerga nada.
 */
class CurrentClinicScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $user = Auth::guard('api')->user();

        if ($user === null) {
            return;
        }

        $column = $model->getTable().'.clinic_id';

        if ($user->clinic_id === null) {
            $builder->whereIn($column, []);

            return;
        }

        $builder->where($column, $user->clinic_id);
    }
}
