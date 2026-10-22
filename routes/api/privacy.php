<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Privacy\DataSubjectRequestController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rotas de Privacidade (LGPD)
|--------------------------------------------------------------------------
|
| Solicitações do titular sobre os próprios prontuários. A solicitação
| (exportação ou exclusão) é registrada pelo próprio cliente ou, com
| privacy.manage, pela clínica em nome dele; a execução exige privacy.manage.
| Direito do titular não para com o teste gratuito vencido nem com a
| assinatura suspensa, cancelada ou bloqueada: o arquivo inteiro fica fora do
| clinic.readable e do clinic.writable.
|
*/

Route::withoutMiddleware(['clinic.readable', 'clinic.writable'])->group(function (): void {
    Route::middleware('role:client')->group(function (): void {
        Route::get('/privacy/requests', [DataSubjectRequestController::class, 'index']);
        Route::post('/privacy/requests', [DataSubjectRequestController::class, 'store']);
    });

    Route::middleware('permission:privacy.manage')->group(function (): void {
        Route::get('/privacy/requests/clients/{client}', [DataSubjectRequestController::class, 'indexForClient']);
        Route::post('/privacy/requests/clients/{client}', [DataSubjectRequestController::class, 'storeForClient']);
        Route::post('/privacy/requests/{dataSubjectRequest}/export', [DataSubjectRequestController::class, 'export']);
        Route::post('/privacy/requests/{dataSubjectRequest}/anonymize', [DataSubjectRequestController::class, 'anonymize']);
    });
});
