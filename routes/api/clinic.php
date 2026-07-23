<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Clinic\ClinicSettingsController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rotas de Configuração da Clínica
|--------------------------------------------------------------------------
|
| Configuração da própria clínica (fuso e janela de funcionamento).
| Exigem autenticação e papel 'admin' ou 'owner'.
|
*/

Route::middleware('role:admin|owner')->group(function (): void {
    Route::get('/clinic/settings', [ClinicSettingsController::class, 'show']);
    Route::put('/clinic/settings', [ClinicSettingsController::class, 'update']);
});
