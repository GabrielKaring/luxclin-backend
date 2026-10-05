<?php

declare(strict_types=1);

namespace App\Services\Settings;

use App\Enums\ClinicRole;
use App\Enums\PermissionName;

final readonly class RolePermissions
{
    /**
     * @param  list<PermissionName>  $permissions
     */
    public function __construct(
        public ClinicRole $role,
        public array $permissions,
    ) {}
}
