<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Billing\BillingController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rotas de Assinatura
|--------------------------------------------------------------------------
|
| Só o owner (billing.manage). Ficam fora dos portões de leitura e de escrita
| da clínica: a clínica suspensa, cancelada ou bloqueada precisa conseguir
| consultar a assinatura e pagar.
|
*/

Route::middleware(['onboarding.completed', 'permission:billing.manage'])->group(function (): void {
    Route::get('/billing/plans', [BillingController::class, 'plans']);
    Route::get('/billing/subscription', [BillingController::class, 'subscription']);
    Route::post('/billing/checkout', [BillingController::class, 'checkout'])
        ->middleware('throttle:billing-checkout');
    Route::post('/billing/checkout/verify', [BillingController::class, 'verify'])
        ->middleware('throttle:billing-verify');
    Route::post('/billing/subscription/change', [BillingController::class, 'change'])
        ->middleware('throttle:billing-checkout');
    Route::delete('/billing/subscription/scheduled-change', [BillingController::class, 'undoScheduledChange'])
        ->middleware('throttle:billing-checkout');
    Route::post('/billing/subscription/cancel', [BillingController::class, 'cancel'])
        ->middleware('throttle:billing-checkout');
});
