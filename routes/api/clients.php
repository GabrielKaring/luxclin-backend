<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Client\ClientController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rotas do Módulo de Clientes/Pacientes
|--------------------------------------------------------------------------
|
| Acesso governado pelas permissões patients.* (admin, owner e recepcionista).
| Clientes são usuários com o papel 'client'.
|
*/

Route::get('/clients', [ClientController::class, 'index'])->middleware('permission:patients.view');
Route::post('/clients', [ClientController::class, 'store'])->middleware('permission:patients.create');
Route::get('/clients/{client}', [ClientController::class, 'show'])->middleware('permission:patients.view');
Route::get('/clients/{client}/appointments', [ClientController::class, 'appointments'])->middleware('permission:patients.view');
Route::put('/clients/{client}', [ClientController::class, 'update'])->middleware('permission:patients.edit');
Route::delete('/clients/{client}', [ClientController::class, 'destroy'])->middleware('permission:patients.delete');
