<?php

declare(strict_types=1);

namespace App\Repositories\Concerns;

use App\Models\ProfessionalProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

trait QueriesProfessionalsInClinic
{
    /**
     * Quem atende é quem tem perfil profissional na clínica, qualquer que seja o papel.
     *
     * @return Builder<User>
     */
    protected function withProfessionalProfileInClinic(string $clinicId): Builder
    {
        $profilesTable = (new ProfessionalProfile)->getTable();

        return User::query()
            ->where('users.clinic_id', $clinicId)
            ->whereExists(fn (QueryBuilder $query) => $query
                ->from($profilesTable)
                ->whereColumn("{$profilesTable}.user_id", 'users.id')
                ->where("{$profilesTable}.clinic_id", $clinicId));
    }
}
