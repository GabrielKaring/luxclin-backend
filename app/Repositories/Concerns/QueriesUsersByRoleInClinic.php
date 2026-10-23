<?php

declare(strict_types=1);

namespace App\Repositories\Concerns;

use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

trait QueriesUsersByRoleInClinic
{
    /**
     * Consulta o pivô direto: a relação roles() do Spatie filtraria pelo team ambiente, não pelo $clinicId.
     *
     * @param  list<string>  $roles
     * @return Builder<User>
     */
    protected function withRoleInClinic(string $clinicId, array $roles): Builder
    {
        return User::query()
            ->where('users.clinic_id', $clinicId)
            ->whereExists($this->roleInClinic($clinicId, $roles));
    }

    /**
     * @param  list<string>  $roles
     * @return Closure(QueryBuilder): QueryBuilder
     */
    protected function roleInClinic(string $clinicId, array $roles): Closure
    {
        $pivotTable = config('permission.table_names.model_has_roles');
        $rolesTable = config('permission.table_names.roles');
        $morphKey = config('permission.column_names.model_morph_key');
        $teamKey = config('permission.column_names.team_foreign_key');
        $roleKey = config('permission.column_names.role_pivot_key') ?? 'role_id';

        return fn (QueryBuilder $query) => $query
            ->from($pivotTable)
            ->join($rolesTable, "{$rolesTable}.id", '=', "{$pivotTable}.{$roleKey}")
            ->whereColumn("{$pivotTable}.{$morphKey}", 'users.id')
            ->where("{$pivotTable}.model_type", (new User)->getMorphClass())
            ->where("{$pivotTable}.{$teamKey}", $clinicId)
            ->where(fn (QueryBuilder $scope) => $scope
                ->whereNull("{$rolesTable}.{$teamKey}")
                ->orWhere("{$rolesTable}.{$teamKey}", $clinicId))
            ->where("{$rolesTable}.guard_name", 'api')
            ->whereIn("{$rolesTable}.name", $roles);
    }
}
