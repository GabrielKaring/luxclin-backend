<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Internal\EvaluationUnitsController;
use App\Http\Controllers\Api\Internal\FeatureSnapshotController;
use App\Http\Controllers\Api\Internal\ProcedurePropensityController;
use App\Http\Controllers\Api\Internal\ProcedureSequenceController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rotas Internas — Feature Store de ML
|--------------------------------------------------------------------------
|
| Consumidas pelo serviço de ML (repo luxclin-ml-service), nunca pelo
| frontend. Ficam fora do /v1 porque a versão que importa aqui é a do
| conjunto de features (`feature_version`, no corpo da resposta), e não a do
| contrato HTTP desta API.
|
| Autenticação é por token de serviço (EnsureFeatureStoreToken), não por
| Passport: do outro lado há um processo, não uma sessão de usuário. Como
| consequência não existe usuário no guard `api` e o HasTenantScope é no-op —
| a clínica vem do header X-Tenant-Id e é aplicada explicitamente na consulta.
|
*/

Route::prefix('feature-store')
    ->middleware(['feature-store.token', 'throttle:internal-feature-store'])
    ->group(function (): void {
        Route::get('/clients/{client}', [FeatureSnapshotController::class, 'show'])
            ->whereUuid('client')
            ->name('internal.feature-store.show');

        Route::get('/procedure-propensity', [ProcedurePropensityController::class, 'show'])
            ->name('internal.feature-store.propensity');

        Route::get('/procedure-sequences', [ProcedureSequenceController::class, 'show'])
            ->name('internal.feature-store.sequences');

        Route::get('/evaluation-units', [EvaluationUnitsController::class, 'show'])
            ->name('internal.feature-store.evaluation-units');
    });
