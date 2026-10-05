<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Settings;

use App\Enums\ClinicRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdatePermissionMatrixRequest;
use App\Http\Resources\PermissionMatrixResource;
use App\Http\Resources\RolePermissionsResource;
use App\Services\Settings\PermissionMatrixService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PermissionMatrixController extends Controller
{
    public function __construct(
        private readonly PermissionMatrixService $service,
    ) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json([
            'data' => new PermissionMatrixResource($this->service->show($request->user())),
        ]);
    }

    public function update(UpdatePermissionMatrixRequest $request, ClinicRole $role): JsonResponse
    {
        return response()->json([
            'data' => new RolePermissionsResource(
                $this->service->update($request->user(), $role, $request->permissions()),
            ),
        ]);
    }
}
