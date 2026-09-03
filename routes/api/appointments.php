<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Appointment\AppointmentController;
use App\Http\Controllers\Api\V1\Appointment\AppointmentLookupController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rotas do Módulo de Agendamentos (recepção/admin)
|--------------------------------------------------------------------------
|
| Agendamento com validação simultânea de recursos (US-BE-007). Todas as
| rotas exigem autenticação e papel 'admin', 'owner' ou 'receptionist'.
|
*/

Route::middleware('role:admin|owner|receptionist')->group(function (): void {
    Route::get('/appointments/availability', [AppointmentController::class, 'availability']);
    Route::get('/procedures/{procedure}/professionals', [AppointmentLookupController::class, 'professionals']);
    Route::get('/procedures/{procedure}/rooms', [AppointmentLookupController::class, 'rooms']);
    Route::get('/appointments', [AppointmentController::class, 'index']);
    Route::post('/appointments', [AppointmentController::class, 'store']);
    Route::put('/appointments/{id}', [AppointmentController::class, 'update']);
    Route::patch('/appointments/{id}/confirm', [AppointmentController::class, 'confirm']);
    Route::patch('/appointments/{id}/cancel', [AppointmentController::class, 'cancel']);
    Route::patch('/appointments/{id}/no-show', [AppointmentController::class, 'noShow']);
});

// Check-in pode ser feito também pelo profissional que inicia o atendimento.
Route::middleware('role:admin|owner|receptionist|professional')->group(function (): void {
    Route::patch('/appointments/{id}/check-in', [AppointmentController::class, 'checkIn']);
});
