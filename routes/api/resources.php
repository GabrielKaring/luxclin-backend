<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Resource\EquipmentController;
use App\Http\Controllers\Api\V1\Resource\ProcedureController;
use App\Http\Controllers\Api\V1\Resource\RoomController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rotas do Módulo de Recursos Físicos
|--------------------------------------------------------------------------
|
| Todas as rotas aqui exigem autenticação e papel 'admin' ou 'owner'.
|
*/

Route::middleware('role:admin|owner')->group(function (): void {
    Route::get('/rooms', [RoomController::class, 'index']);
    Route::post('/rooms', [RoomController::class, 'store']);
    Route::put('/rooms/{room}', [RoomController::class, 'update']);
    Route::delete('/rooms/{room}', [RoomController::class, 'destroy']);

    Route::get('/equipment', [EquipmentController::class, 'index']);
    Route::post('/equipment', [EquipmentController::class, 'store']);
    Route::put('/equipment/{equipment}', [EquipmentController::class, 'update']);
    Route::delete('/equipment/{equipment}', [EquipmentController::class, 'destroy']);

    Route::get('/procedures', [ProcedureController::class, 'index']);
    Route::post('/procedures', [ProcedureController::class, 'store']);
    Route::put('/procedures/{procedure}', [ProcedureController::class, 'update']);
    Route::delete('/procedures/{procedure}', [ProcedureController::class, 'destroy']);
});
