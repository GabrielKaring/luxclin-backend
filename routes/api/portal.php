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
| Registro público; demais rotas exigem auth, papel 'client' e a permissão
| 'patients.view-own-portal'. A permissão fica no grupo, e não em rota solta, para
| que a próxima rota do portal não nasça sem ela — e para não proteger a leitura
| do cadastro deixando a escrita aberta. Clínica que não concluiu o cadastro não
| atende ninguém pelo portal — nem para registrar, nem para agendar. Clínica com
| o teste gratuito vencido ou a assinatura suspensa só deixa o cliente consultar,
| e a bloqueada nem isso. O portal é o módulo client_portal do plano, checado
| depois do acesso da clínica e antes da permissão, na mesma ordem das rotas
| internas.
|
*/

Route::post('/register', [PortalAuthController::class, 'register'])->middleware('throttle:portal-register');
Route::post('/register/confirm', [PortalAuthController::class, 'confirm'])->middleware('throttle:credential-exchange');

Route::middleware(['auth:api', 'throttle:authenticated', 'role:client', 'onboarding.completed', 'clinic.readable', 'clinic.writable', 'plan.module:client_portal', 'permission:patients.view-own-portal'])->group(function (): void {
    Route::get('/profile', [PortalProfileController::class, 'show']);
    Route::patch('/profile', [PortalProfileController::class, 'update']);
    Route::get('/procedures', [PortalProcedureController::class, 'index']);
    Route::get('/availability', [PortalAppointmentController::class, 'availability']);
    Route::get('/appointments', [PortalAppointmentController::class, 'index']);
    Route::post('/appointments', [PortalAppointmentController::class, 'store']);
    Route::patch('/appointments/{id}/cancel', [PortalAppointmentController::class, 'cancel'])->whereUuid('id');
});
