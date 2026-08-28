<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\DashboardController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rotas do Painel Administrativo
|--------------------------------------------------------------------------
|
| Indicadores operacionais da clínica. Faturamento não vem por aqui: sai do
| módulo financeiro, que tem gate de permissão próprio.
|
*/

Route::middleware('role:admin|owner|receptionist')->group(function (): void {
    Route::get('/dashboard', DashboardController::class);
});
