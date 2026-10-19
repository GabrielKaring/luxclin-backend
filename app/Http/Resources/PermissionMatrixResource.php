<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\PermissionName;
use App\Services\Settings\MatrixModule;
use App\Services\Settings\PermissionMatrix;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Catálogo da matriz agrupado por módulo, e o conjunto de cada papel de equipe da clínica.
 *
 * @mixin PermissionMatrix
 */
class PermissionMatrixResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'modules' => array_map(fn (MatrixModule $entry): array => [
                'key' => $entry->module->value,
                'label' => $entry->module->label(),
                'available' => $entry->requiredPlan === null,
                'required_plan' => $entry->requiredPlan?->value,
                'permissions' => array_map(fn (PermissionName $permission): array => [
                    'key' => $permission->value,
                    'label' => $permission->label(),
                ], $entry->module->matrixPermissions()),
            ], $this->modules),
            'roles' => RolePermissionsResource::collection($this->roles),
        ];
    }
}
