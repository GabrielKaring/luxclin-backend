<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\Procedure;
use App\Repositories\Contracts\ProcedureRepositoryInterface;

class ProcedureRepository implements ProcedureRepositoryInterface
{
    public function findActiveForClinic(string $clinicId, string $id): ?Procedure
    {
        return Procedure::query()
            ->where('clinic_id', $clinicId)
            ->where('is_active', true)
            ->find($id);
    }
}
