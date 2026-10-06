<?php

declare(strict_types=1);

use App\Enums\ClinicRole;
use App\Http\Controllers\Api\V1\Settings\PermissionMatrixController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rotas de Configurações da Equipe
|--------------------------------------------------------------------------
|
| Matriz papel × permissão da própria clínica. Papel fora dos quatro de
| equipe (inclusive o client) não casa com a rota e responde 404.
|
*/

Route::middleware('permission:settings.manage-team')->group(function (): void {
    Route::get('/settings/permissions', [PermissionMatrixController::class, 'show']);
    Route::put('/settings/permissions/{role}', [PermissionMatrixController::class, 'update'])
        ->whereIn('role', array_column(ClinicRole::cases(), 'value'));
});
