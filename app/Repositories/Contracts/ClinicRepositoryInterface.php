<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\Clinic;

interface ClinicRepositoryInterface
{
    public function find(string $id): ?Clinic;

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Clinic $clinic, array $data): Clinic;
}
