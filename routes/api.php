<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Auth\MeController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\UserController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes - Luxclin
|--------------------------------------------------------------------------
|
| Todas as rotas da API são prefixadas com /api e versionadas com /v1.
| Autenticação via Laravel Passport (OAuth2 Password Grant Proxy).
|
*/

// Health Check (público)
Route::get('/health', HealthController::class);

Route::prefix('v1')->group(function () {
    // Autenticação (pública)
    Route::prefix('auth')->group(base_path('routes/api/auth.php'));

    // Portal do Cliente (registro público + rotas autenticadas com papel 'client')
    Route::prefix('portal')->group(base_path('routes/api/portal.php'));

    // Rotas protegidas por Passport
    Route::middleware('auth:api')->group(function () {
        // Perfil do usuário autenticado
        Route::get('/me', [MeController::class, 'show']);

        // Gestão de Usuários (admin e owner)
        Route::middleware('role:admin|owner')->group(function (): void {
            Route::get('/users', [UserController::class, 'index']);
            Route::post('/users', [UserController::class, 'store']);
            Route::put('/users/{user}', [UserController::class, 'update']);
        });

        // Módulo Financeiro (proteção role:admin|owner aplicada dentro do arquivo)
        require base_path('routes/api/financial.php');

        // Módulo de Recursos Físicos (proteção role:admin|owner aplicada dentro do arquivo)
        require base_path('routes/api/resources.php');

        // Módulo de Agendamentos (proteção de papéis aplicada dentro do arquivo)
        require base_path('routes/api/appointments.php');

        // Módulo de Clientes/Pacientes (proteção via permissões patients.* aplicada dentro do arquivo)
        require base_path('routes/api/clients.php');
    });
});
