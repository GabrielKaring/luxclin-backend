<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\ProfessionalController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rotas de Profissionais
|--------------------------------------------------------------------------
|
| Listagem que alimenta os filtros da agenda e do financeiro.
|
*/

Route::middleware('role:admin|owner|receptionist')->group(function (): void {
    Route::get('/professionals', ProfessionalController::class);
});
