<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Portal\PortalAppointmentController;
use App\Http\Controllers\Api\V1\Portal\PortalAuthController;
use App\Http\Controllers\Api\V1\Portal\PortalProcedureController;
use App\Http\Controllers\Api\V1\Portal\PortalProfileController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rotas do Portal do Cliente
|--------------------------------------------------------------------------
|
| Registro público; demais rotas exigem auth e papel 'client'. Clínica que não
| concluiu o cadastro não atende ninguém pelo portal — nem para registrar, nem
| para agendar.
|
*/

Route::post('/register', [PortalAuthController::class, 'register']);

Route::middleware(['auth:api', 'role:client', 'onboarding.completed'])->group(function (): void {
    Route::get('/profile', [PortalProfileController::class, 'show'])->middleware('permission:patients.view-own-portal');
    Route::patch('/profile', [PortalProfileController::class, 'update']);
    Route::get('/procedures', [PortalProcedureController::class, 'index']);
    Route::get('/availability', [PortalAppointmentController::class, 'availability']);
    Route::get('/appointments', [PortalAppointmentController::class, 'index']);
    Route::post('/appointments', [PortalAppointmentController::class, 'store']);
    Route::patch('/appointments/{id}/cancel', [PortalAppointmentController::class, 'cancel']);
});
