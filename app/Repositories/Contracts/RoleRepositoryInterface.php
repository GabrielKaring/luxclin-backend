<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

interface RoleRepositoryInterface
{
    public function provisionClinicRoles(string $clinicId): void;
}
