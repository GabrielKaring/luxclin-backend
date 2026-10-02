<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Financial\CommissionController;
use App\Http\Controllers\Api\V1\Financial\CommissionStatementController;
use App\Http\Controllers\Api\V1\Financial\FinancialExportController;
use App\Http\Controllers\Api\V1\Financial\FinancialReportController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rotas do Módulo Financeiro
|--------------------------------------------------------------------------
|
| Acesso governado pelas permissões financial.*: o extrato de comissões é
| aberto a quem tem financial.view-own-commissions (owner, admin e
| profissional), enquanto a visão de gestão e o fechamento do período
| exigem financial.view-reports (owner e admin). O profissional só enxerga
| as próprias comissões — regra aplicada no CommissionService.
|
*/

Route::get('/commissions', [CommissionController::class, 'index'])
    ->middleware('permission:financial.view-own-commissions');
Route::get('/commissions/export', CommissionStatementController::class)
    ->middleware(['permission:financial.view-own-commissions', 'throttle:financial-export']);

Route::middleware('permission:financial.view-reports')->group(function (): void {
    Route::get('/financial/summary', [CommissionController::class, 'summary']);
    Route::get('/financial/revenue-daily', [FinancialReportController::class, 'revenueDaily']);
    Route::get('/financial/revenue-by-procedure', [FinancialReportController::class, 'revenueByProcedure']);
    Route::get('/financial/revenue-by-professional', [FinancialReportController::class, 'revenueByProfessional']);
    Route::get('/financial/export', [FinancialExportController::class, 'export'])
        ->middleware('throttle:financial-export');
    Route::post('/commissions/close', [CommissionController::class, 'close']);
});
