<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Privacy\DataSubjectRequestController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rotas de Privacidade (LGPD)
|--------------------------------------------------------------------------
|
| Solicitações do titular sobre os próprios prontuários. O cliente registra
| a solicitação (exportação ou exclusão); a execução é de admin/owner.
|
*/

Route::middleware('role:client')->group(function (): void {
    Route::get('/privacy/requests', [DataSubjectRequestController::class, 'index']);
    Route::post('/privacy/requests', [DataSubjectRequestController::class, 'store']);
});

Route::middleware('role:admin|owner')->group(function (): void {
    Route::get('/privacy/requests/clients/{client}', [DataSubjectRequestController::class, 'indexForClient']);
    Route::post('/privacy/requests/{dataSubjectRequest}/export', [DataSubjectRequestController::class, 'export']);
    Route::post('/privacy/requests/{dataSubjectRequest}/anonymize', [DataSubjectRequestController::class, 'anonymize']);
});
