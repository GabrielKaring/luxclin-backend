<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Financial\CommissionController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rotas do Módulo Financeiro
|--------------------------------------------------------------------------
|
| Todas as rotas aqui exigem autenticação e papel 'admin' ou 'owner'.
|
*/

Route::middleware('role:admin|owner')->group(function (): void {
    Route::get('/commissions', [CommissionController::class, 'index']);
    Route::get('/financial/summary', [CommissionController::class, 'summary']);
    Route::post('/commissions/close', [CommissionController::class, 'close']);
});
