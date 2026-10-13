<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\PermissionModule;
use App\Enums\PermissionName;
use App\Services\Settings\RolePermissions;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Catálogo da matriz agrupado por módulo, e o conjunto de cada papel de equipe da clínica.
 *
 * @property list<RolePermissions> $resource
 */
class PermissionMatrixResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'modules' => array_map(fn (PermissionModule $module): array => [
                'key' => $module->value,
                'label' => $module->label(),
                'permissions' => array_map(fn (PermissionName $permission): array => [
                    'key' => $permission->value,
                    'label' => $permission->label(),
                ], $module->matrixPermissions()),
            ], PermissionModule::matrix()),
            'roles' => RolePermissionsResource::collection($this->resource),
        ];
    }
}
