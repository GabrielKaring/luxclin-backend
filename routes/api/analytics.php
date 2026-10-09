<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Analytics\AgeBandController;
use App\Http\Controllers\Api\V1\Analytics\NextProcedureController;
use App\Http\Controllers\Api\V1\Analytics\ProcedurePropensityController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rotas de Analytics
|--------------------------------------------------------------------------
|
| Recomendação de procedimentos: propensão e próximos procedimentos. Todas as rotas exigem a permissão analytics.view.
|
*/

Route::middleware('permission:analytics.view')->prefix('analytics')->group(function (): void {
    Route::get('/age-bands', AgeBandController::class);
    Route::get('/procedure-propensity', [ProcedurePropensityController::class, 'byAgeBand']);
    Route::get('/procedure-propensity/clients/{client}', [ProcedurePropensityController::class, 'byClient']);
    Route::get('/next-procedure', [NextProcedureController::class, 'byProcedure']);
    Route::get('/next-procedure/clients/{client}', [NextProcedureController::class, 'byClient']);
});
