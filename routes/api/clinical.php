<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Clinical\AppliedProductController;
use App\Http\Controllers\Api\V1\Clinical\ClinicalRecordController;
use App\Http\Controllers\Api\V1\Clinical\ClinicalRecordPhotoController;
use App\Http\Controllers\Api\V1\Clinical\CompareController;
use App\Http\Controllers\Api\V1\Clinical\TimelineController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rotas do Módulo de Prontuário (evolução clínica)
|--------------------------------------------------------------------------
|
| Acesso governado pelas permissões medical-records.* (owner, admin e
| profissional). Profissional só acessa pacientes que atendeu — regra
| aplicada no ClinicalRecordService.
|
*/

Route::middleware('permission:medical-records.create')->group(function (): void {
    Route::post('/appointments/{appointment}/records', [ClinicalRecordController::class, 'store']);
    Route::post('/appointments/{appointment}/records/{record}/photos', [ClinicalRecordPhotoController::class, 'store'])
        ->middleware('throttle:clinical-upload');
    Route::post('/records/{record}/finalize', [ClinicalRecordController::class, 'finalize']);
    Route::post('/records/{record}/addenda', [ClinicalRecordController::class, 'storeAddendum']);
});

Route::put('/records/{record}', [ClinicalRecordController::class, 'update'])
    ->middleware('permission:medical-records.update');

Route::get('/clients/{client}/timeline', [TimelineController::class, 'show'])
    ->middleware('permission:medical-records.view');

Route::get('/clients/{client}/compare', CompareController::class)
    ->middleware('permission:medical-records.view');

Route::get('/clinical/applied-products', AppliedProductController::class)
    ->middleware('permission:medical-records.view');
