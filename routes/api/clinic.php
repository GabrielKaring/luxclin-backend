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
| A leitura alcança todo perfil que opera a agenda, porque a grade desenha a
| faixa de horas a partir do expediente. A escrita segue restrita.
|
*/

Route::middleware('role:admin|owner|receptionist|professional')->group(function (): void {
    Route::get('/clinic/settings', [ClinicSettingsController::class, 'show']);
});

Route::middleware('role:admin|owner')->group(function (): void {
    Route::put('/clinic/settings', [ClinicSettingsController::class, 'update']);
});
