<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\DashboardActivityController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\ProfessionalDashboardController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rotas do Painel Administrativo
|--------------------------------------------------------------------------
|
| Indicadores operacionais da clínica. Faturamento não vem por aqui: sai do
| módulo financeiro, que tem gate de permissão próprio. A exceção é a comissão
| do dia no painel do profissional, que o service anula sem o módulo financeiro
| ou sem financial.view-own-commissions.
|
*/

Route::middleware('permission:dashboard.view')->group(function (): void {
    Route::get('/dashboard', DashboardController::class);
    Route::get('/dashboard/activity', DashboardActivityController::class);
});

Route::get('/dashboard/professional', ProfessionalDashboardController::class)
    ->middleware('permission:appointments.view-own');
