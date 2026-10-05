<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use Spatie\Permission\Exceptions\PermissionDoesNotExist;

interface RoleRepositoryInterface
{
    public function provisionClinicRoles(string $clinicId): void;
}
