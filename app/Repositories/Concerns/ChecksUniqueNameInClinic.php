<?php

declare(strict_types=1);

namespace App\Repositories\Concerns;

use Illuminate\Database\Eloquent\Model;

trait ChecksUniqueNameInClinic
{
    /**
     * Existência de outro registro com o mesmo nome na clínica. Models com
     * SoftDeletes já excluem os removidos pelo scope global do Eloquent.
     *
     * @param  class-string<Model>  $model
     */
    protected function nameExistsInClinicIn(string $model, string $name, string $clinicId, ?string $ignoreId = null): bool
    {
        return $model::query()
            ->where('clinic_id', $clinicId)
            ->where('name', $name)
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
            ->exists();
    }
}
