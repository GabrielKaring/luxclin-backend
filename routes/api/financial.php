<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Financial\CommissionController;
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

Route::middleware('permission:financial.view-reports')->group(function (): void {
    Route::get('/financial/summary', [CommissionController::class, 'summary']);
    Route::post('/commissions/close', [CommissionController::class, 'close']);
});
