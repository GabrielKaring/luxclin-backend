<?php

declare(strict_types=1);

namespace App\Repositories\Concerns;

use Illuminate\Database\Eloquent\Model;

trait ChecksExistsInClinic
{
    /**
     * Existência do registro dentro da clínica. Models com SoftDeletes já
     * excluem os removidos pelo próprio scope global do Eloquent.
     *
     * @param  class-string<Model>  $model
     */
    protected function existsInClinicIn(string $model, string $id, string $clinicId): bool
    {
        return $model::query()
            ->where('clinic_id', $clinicId)
            ->whereKey($id)
            ->exists();
    }
}
