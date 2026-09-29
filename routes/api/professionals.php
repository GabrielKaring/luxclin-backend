<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\ProfessionalController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rotas de Profissionais
|--------------------------------------------------------------------------
|
| Listagem da equipe (também usada pelos filtros da agenda e do financeiro),
| cadastro com convite e edição.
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
});
