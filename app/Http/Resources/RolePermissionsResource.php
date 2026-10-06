<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\PermissionName;
use App\Services\Settings\RolePermissions;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin RolePermissions
 */
class RolePermissionsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'name' => $this->role->value,
            'editable' => $this->role->isEditable(),
            'permissions' => array_map(fn (PermissionName $permission): string => $permission->value, $this->permissions),
        ];
    }
}
