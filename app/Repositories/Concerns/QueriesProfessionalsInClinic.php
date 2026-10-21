<?php

declare(strict_types=1);

namespace App\Repositories\Concerns;

use App\Models\ProfessionalProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Query\Builder as QueryBuilder;

trait QueriesProfessionalsInClinic
{
    /**
     * @return Builder<User>
     */
    protected function withProfessionalProfileInClinic(string $clinicId): Builder
    {
        return $this->whereProfessionalInClinic(User::query(), $clinicId);
    }

    /**
     * Quem atende é quem tem perfil profissional na clínica, qualquer que seja o papel.
     */
    protected function whereProfessionalInClinic(Builder|BelongsToMany $query, string $clinicId): Builder|BelongsToMany
    {
        $profilesTable = (new ProfessionalProfile)->getTable();

        return $query
            ->where('users.clinic_id', $clinicId)
            ->whereExists(fn (QueryBuilder $exists) => $exists
                ->from($profilesTable)
                ->whereColumn("{$profilesTable}.user_id", 'users.id')
                ->where("{$profilesTable}.clinic_id", $clinicId));
    }
}
