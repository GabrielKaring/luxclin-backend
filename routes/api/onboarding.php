<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Onboarding\OnboardingSessionController;
use App\Http\Controllers\Api\V1\Onboarding\OnboardingStepController;
use App\Http\Controllers\Api\V1\Onboarding\ResendInvitationController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Onboarding da Clínica
|--------------------------------------------------------------------------
|
| Cadastro da clínica recém-provisionada, a partir do link do convite.
| A abertura do convite é pública — é ela que estabelece a sessão do owner,
| que ainda não tem senha. Os passos seguintes exigem sessão e papel owner.
|
*/

Route::post('/session', OnboardingSessionController::class)->middleware('throttle:credential-exchange');

Route::post('/resend', ResendInvitationController::class)->middleware('throttle:onboarding-resend');

Route::middleware(['auth:api', 'throttle:authenticated', 'role:owner'])->group(function (): void {
    Route::post('/password', [OnboardingStepController::class, 'password']);
    Route::post('/profile', [OnboardingStepController::class, 'profile']);
    Route::post('/clinic', [OnboardingStepController::class, 'clinic']);
    Route::post('/preferences', [OnboardingStepController::class, 'preferences']);
});
