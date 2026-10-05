<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Appointment\AppointmentController;
use App\Http\Controllers\Api\V1\Appointment\AppointmentLookupController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rotas do Módulo de Agendamentos
|--------------------------------------------------------------------------
|
| Agendamento com validação simultânea de recursos. A leitura da agenda e os
| lookups do agendamento exigem appointments.view-all; criar exige
| appointments.create; editar, confirmar, cancelar e marcar falta exigem
| appointments.edit; o check-in exige appointments.check-in.
|
*/

Route::middleware('permission:appointments.view-all')->group(function (): void {
    Route::get('/appointments/availability', [AppointmentController::class, 'availability']);
    Route::get('/procedures/{procedure}/professionals', [AppointmentLookupController::class, 'professionals']);
    Route::get('/procedures/{procedure}/rooms', [AppointmentLookupController::class, 'rooms']);
    Route::get('/appointments', [AppointmentController::class, 'index']);
});

Route::post('/appointments', [AppointmentController::class, 'store'])->middleware('permission:appointments.create');

Route::middleware('permission:appointments.edit')->group(function (): void {
    Route::put('/appointments/{id}', [AppointmentController::class, 'update']);
    Route::patch('/appointments/{id}/confirm', [AppointmentController::class, 'confirm']);
    Route::patch('/appointments/{id}/cancel', [AppointmentController::class, 'cancel']);
    Route::patch('/appointments/{id}/no-show', [AppointmentController::class, 'noShow']);
});

// Check-in tem permissão própria porque é feito também pelo profissional que inicia o atendimento.
Route::patch('/appointments/{id}/check-in', [AppointmentController::class, 'checkIn'])
    ->middleware('permission:appointments.check-in');
