<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Auth\MeController;
use App\Http\Controllers\Api\V1\Clinical\ClinicalPhotoController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\ProfessionalController;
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

    // Onboarding da clínica (abertura pública do convite + passos autenticados)
    Route::prefix('onboarding')->group(base_path('routes/api/onboarding.php'));

    // Servir foto clínica via URL assinada (acesso autorizado pela assinatura).
    // Usado apenas por discos sem URL temporária nativa (dev/testes).
    Route::get('/clinical/photos/{photo}/{variant}', ClinicalPhotoController::class)
        ->middleware('signed')
        ->whereIn('variant', ['full', 'thumb'])
        ->name('clinical.photos.serve');

    // Rotas protegidas por Passport
    Route::middleware('auth:api')->group(function () {
        Route::get('/me', [MeController::class, 'show']);

        // O resto da API só atende clínica com o cadastro concluído.
        Route::middleware('onboarding.completed')->group(function (): void {

            // Gestão de Usuários (admin e owner)
            Route::middleware('role:admin|owner')->group(function (): void {
                Route::get('/users', [UserController::class, 'index']);
                Route::post('/users', [UserController::class, 'store']);
                Route::put('/users/{user}', [UserController::class, 'update']);
            });

            // Painel administrativo e profissionais da clínica (filtro da agenda
            // e do financeiro)
            Route::middleware('role:admin|owner|receptionist')->group(function (): void {
                Route::get('/dashboard', DashboardController::class);
                Route::get('/professionals', ProfessionalController::class);
            });

            // Módulo Financeiro (proteção permission:financial.* aplicada dentro do arquivo)
            require base_path('routes/api/financial.php');

            // Módulo de Recursos Físicos (proteção role:admin|owner aplicada dentro do arquivo)
            require base_path('routes/api/resources.php');

            // Configuração da Clínica (proteção role:admin|owner aplicada dentro do arquivo)
            require base_path('routes/api/clinic.php');

            // Módulo de Prontuário (permissões medical-records.*)
            require base_path('routes/api/clinical.php');

            // Módulo de Agendamentos (proteção de papéis aplicada dentro do arquivo)
            require base_path('routes/api/appointments.php');

            // Módulo de Clientes/Pacientes (proteção via permissões patients.* aplicada dentro do arquivo)
            require base_path('routes/api/clients.php');

            // Módulo de Privacidade/LGPD (proteção de papéis aplicada dentro do arquivo)
            require base_path('routes/api/privacy.php');
        });
    });
});
