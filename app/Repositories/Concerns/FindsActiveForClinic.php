<?php

declare(strict_types=1);

namespace App\Repositories\Concerns;

use Illuminate\Database\Eloquent\Model;

/**
 * Centraliza a busca de um registro ATIVO da clínica (clinic_id + is_active),
 * compartilhada pelos repositories de recursos físicos.
 */
trait FindsActiveForClinic
{
    /**
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $model
     * @return TModel|null
     */
    protected function findActiveForClinicIn(string $model, string $clinicId, string $id): ?Model
    {
        return $model::query()
            ->where('clinic_id', $clinicId)
            ->where('is_active', true)
            ->find($id);
    }
}
