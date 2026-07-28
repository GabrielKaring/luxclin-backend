<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\Clinic;
use App\Repositories\Contracts\ClinicRepositoryInterface;

class ClinicRepository implements ClinicRepositoryInterface
{
    public function find(string $id): ?Clinic
    {
        return Clinic::query()->find($id);
    }

    public function exists(string $id): bool
    {
        return Clinic::query()->whereKey($id)->exists();
    }

    public function update(Clinic $clinic, array $data): Clinic
    {
        $clinic->update($data);

        return $clinic->fresh();
    }
}
