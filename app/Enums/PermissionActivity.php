<?php

declare(strict_types=1);

namespace App\Enums;

enum PermissionActivity: string
{
    case RolePermissionGranted = 'role.permission_granted';
    case RolePermissionRevoked = 'role.permission_revoked';
    case UserRoleAssigned = 'user.role_assigned';
    case UserRoleChanged = 'user.role_changed';

    public static function of(bool $granted): self
    {
        return $granted ? self::RolePermissionGranted : self::RolePermissionRevoked;
    }
}
