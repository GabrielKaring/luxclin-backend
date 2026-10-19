<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Resource\EquipmentController;
use App\Http\Controllers\Api\V1\Resource\MaintenanceWindowController;
use App\Http\Controllers\Api\V1\Resource\ProcedureController;
use App\Http\Controllers\Api\V1\Resource\RoomController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rotas do Módulo de Recursos Físicos
|--------------------------------------------------------------------------
|
| Salas, equipamentos e janelas de manutenção exigem resources.manage; o
| catálogo de procedimentos exige settings.manage-services.
|
*/

Route::middleware('permission:resources.manage')->group(function (): void {
    Route::get('/rooms', [RoomController::class, 'index']);
    Route::get('/rooms/occupancy', [RoomController::class, 'occupancy']);
    Route::post('/rooms', [RoomController::class, 'store']);
    Route::put('/rooms/{room}', [RoomController::class, 'update']);
    Route::delete('/rooms/{room}', [RoomController::class, 'destroy']);
    Route::post('/rooms/{room}/activate', [RoomController::class, 'activate']);
    Route::post('/rooms/{room}/deactivate', [RoomController::class, 'deactivate']);

    Route::get('/equipment', [EquipmentController::class, 'index']);
    Route::get('/equipment/lookup', [EquipmentController::class, 'lookup']);
    Route::get('/equipment/occupancy', [EquipmentController::class, 'occupancy']);
    Route::post('/equipment', [EquipmentController::class, 'store']);
    Route::put('/equipment/{equipment}', [EquipmentController::class, 'update']);
    Route::delete('/equipment/{equipment}', [EquipmentController::class, 'destroy']);
    Route::post('/equipment/{equipment}/activate', [EquipmentController::class, 'activate']);
    Route::post('/equipment/{equipment}/deactivate', [EquipmentController::class, 'deactivate']);

    Route::get('/maintenance-windows', [MaintenanceWindowController::class, 'index']);
    Route::post('/maintenance-windows', [MaintenanceWindowController::class, 'store']);
    Route::put('/maintenance-windows/{id}', [MaintenanceWindowController::class, 'update'])->whereUuid('id');
    Route::delete('/maintenance-windows/{id}', [MaintenanceWindowController::class, 'destroy'])->whereUuid('id');
});

Route::middleware('permission:settings.manage-services')->group(function (): void {
    Route::get('/procedures', [ProcedureController::class, 'index']);
    Route::post('/procedures', [ProcedureController::class, 'store']);
    Route::put('/procedures/{procedure}', [ProcedureController::class, 'update']);
    Route::delete('/procedures/{procedure}', [ProcedureController::class, 'destroy']);
    Route::post('/procedures/{procedure}/activate', [ProcedureController::class, 'activate']);
    Route::post('/procedures/{procedure}/deactivate', [ProcedureController::class, 'deactivate']);
});
