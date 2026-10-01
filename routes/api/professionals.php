<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\ProfessionalAbsenceController;
use App\Http\Controllers\Api\V1\ProfessionalController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rotas de Profissionais
|--------------------------------------------------------------------------
|
| Listagem da equipe (também usada pelos filtros da agenda e do financeiro),
| cadastro com convite, edição e ausências.
|
*/

Route::middleware('role:admin|owner|receptionist')->group(function (): void {
    Route::get('/professionals', [ProfessionalController::class, 'index']);
});

Route::middleware('role:admin|owner')->group(function (): void {
    Route::post('/professionals', [ProfessionalController::class, 'store']);
    Route::put('/professionals/{professional}', [ProfessionalController::class, 'update'])
        ->whereUuid('professional')
        ->can('update-professional', 'professional');

    Route::get('/professionals/{professional}/absences', [ProfessionalAbsenceController::class, 'index'])
        ->whereUuid('professional')
        ->can('view-professional', 'professional');

    Route::prefix('/professionals/{professional}/absences')
        ->whereUuid(['professional', 'absence'])
        ->can('update-professional', 'professional')
        ->group(function (): void {
            Route::post('/', [ProfessionalAbsenceController::class, 'store']);
            Route::put('/{absence}', [ProfessionalAbsenceController::class, 'update']);
            Route::delete('/{absence}', [ProfessionalAbsenceController::class, 'destroy']);
        });
});
