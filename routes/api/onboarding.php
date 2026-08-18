<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Onboarding\OnboardingSessionController;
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

Route::post('/session', OnboardingSessionController::class);
