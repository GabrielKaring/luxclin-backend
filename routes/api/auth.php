<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Auth\AuthController;
use App\Http\Controllers\Api\V1\Auth\ChangePasswordController;
use App\Http\Controllers\Api\V1\Auth\ConfirmEmailChangeController;
use App\Http\Controllers\Api\V1\Auth\ForgotPasswordController;
use App\Http\Controllers\Api\V1\Auth\RegisterClinicController;
use App\Http\Controllers\Api\V1\Auth\ResetPasswordController;
use App\Http\Controllers\Api\V1\Auth\SecurityController;
use App\Http\Controllers\Api\V1\Auth\SetPasswordController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rotas de Autenticação
|--------------------------------------------------------------------------
|
| Proxy para o Passport OAuth2. O frontend nunca acessa /oauth/token
| diretamente — toda autenticação passa por aqui.
|
*/

// Cadastro público de clínica. Tem caminho próprio porque `/register` é uma
// ausência deliberada: auto-cadastro de usuário sem clínica não existe e
// responde 404. O que nasce aqui é a intenção de cadastro, não a conta.
Route::post('/register-clinic', RegisterClinicController::class)->middleware('throttle:clinic-registration');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::post('/refresh', [AuthController::class, 'refresh'])->middleware('throttle:token-refresh');
Route::post('/set-password', SetPasswordController::class)->middleware('throttle:credential-exchange');
Route::post('/forgot-password', ForgotPasswordController::class)->middleware('throttle:password-reset');
Route::post('/reset-password', ResetPasswordController::class)->middleware('throttle:credential-exchange');
Route::post('/email-change/confirm', ConfirmEmailChangeController::class)->middleware('throttle:credential-exchange');

Route::middleware(['auth:api', 'throttle:authenticated'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::post('/change-password', ChangePasswordController::class);
});

Route::middleware('auth:api')->group(function (): void {
    Route::get('/sessions', [SecurityController::class, 'index']);
    Route::delete('/sessions', [SecurityController::class, 'destroyAll']);
    Route::delete('/sessions/{id}', [SecurityController::class, 'destroy']);
});
