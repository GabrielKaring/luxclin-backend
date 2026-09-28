<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Analytics\AgeBandController;
use App\Http\Controllers\Api\V1\Analytics\ProcedurePropensityController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rotas de Analytics
|--------------------------------------------------------------------------
|
| Recomendação de procedimentos. Todas as rotas exigem papel 'admin' ou 'owner'.
|
*/

Route::middleware('role:admin|owner')->prefix('analytics')->group(function (): void {
    Route::get('/age-bands', AgeBandController::class);
    Route::get('/procedure-propensity', [ProcedurePropensityController::class, 'byAgeBand']);
    Route::get('/procedure-propensity/clients/{client}', [ProcedurePropensityController::class, 'byClient']);
});
