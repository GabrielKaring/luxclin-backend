<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Clinic\ClinicSettingsController;
use App\Http\Controllers\Api\V1\Clinic\ClinicSetupGuideController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rotas de Configuração da Clínica
|--------------------------------------------------------------------------
|
| Configuração da própria clínica (fuso e janela de funcionamento).
| A leitura alcança todo perfil que opera a agenda, porque a grade desenha a
| faixa de horas a partir do expediente. A escrita segue restrita. O guia de
| configuração é de toda a equipe, e só dela.
|
*/

Route::get('/clinic/settings', [ClinicSettingsController::class, 'show'])
    ->middleware('permission:settings.view-clinic');

Route::put('/clinic/settings', [ClinicSettingsController::class, 'update'])
    ->middleware('permission:settings.manage-clinic');

Route::get('/clinic/setup-guide', [ClinicSetupGuideController::class, 'show'])
    ->middleware('role:owner|admin|professional|receptionist');
