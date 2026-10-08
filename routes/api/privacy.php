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
| a solicitação (exportação ou exclusão); a execução exige privacy.manage.
| Direito do titular não para com o teste gratuito vencido: as escritas daqui
| ficam fora do clinic.writable.
|
*/

Route::middleware('role:client')->group(function (): void {
    Route::get('/privacy/requests', [DataSubjectRequestController::class, 'index']);
    Route::post('/privacy/requests', [DataSubjectRequestController::class, 'store'])->withoutMiddleware('clinic.writable');
});

Route::middleware('permission:privacy.manage')->group(function (): void {
    Route::get('/privacy/requests/clients/{client}', [DataSubjectRequestController::class, 'indexForClient']);
    Route::post('/privacy/requests/{dataSubjectRequest}/export', [DataSubjectRequestController::class, 'export'])->withoutMiddleware('clinic.writable');
    Route::post('/privacy/requests/{dataSubjectRequest}/anonymize', [DataSubjectRequestController::class, 'anonymize'])->withoutMiddleware('clinic.writable');
});
