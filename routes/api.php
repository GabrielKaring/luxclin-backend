<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Appointment\AppointmentConfirmationController;
use App\Http\Controllers\Api\V1\Auth\BroadcastingAuthController;
use App\Http\Controllers\Api\V1\Auth\EmailChangeController;
use App\Http\Controllers\Api\V1\Auth\MeController;
use App\Http\Controllers\Api\V1\Auth\SetupTourController;
use App\Http\Controllers\Api\V1\Client\ClientDocumentFileController;
use App\Http\Controllers\Api\V1\Client\ClientExportFileController;
use App\Http\Controllers\Api\V1\Client\ClientImportReportFileController;
use App\Http\Controllers\Api\V1\Clinical\ClinicalPhotoController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\Webhooks\AbacatePayWebhookController;
use App\Http\Controllers\Api\Webhooks\ResendWebhookController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes - Luxclin
|--------------------------------------------------------------------------
|
| Todas as rotas da API são prefixadas com /api e versionadas com /v1.
| Autenticação via Laravel Passport (OAuth2 Password Grant Proxy).
|
*/

// Health Check (público)
Route::get('/health', HealthController::class);

// Webhook de entregabilidade do provedor de e-mail. Público por natureza: quem
// autentica é a assinatura, verificada no corpo bruto. Fica fora do `/v1`
// porque a versão do payload é do provedor, não do contrato desta API.
Route::post('/webhooks/resend', ResendWebhookController::class)
    ->middleware('throttle:mail-webhook');

// Webhook do gateway de pagamento. Público pelo mesmo motivo: o segredo na query
// prova a origem, e o pagamento é conferido no gateway antes de qualquer efeito.
Route::post('/webhooks/abacatepay', AbacatePayWebhookController::class)
    ->middleware('throttle:billing-webhook');

Route::prefix('v1')->group(function () {
    // Autenticação (pública)
    Route::prefix('auth')->group(base_path('routes/api/auth.php'));

    // Portal do Cliente (registro público + rotas autenticadas com papel 'client')
    Route::prefix('portal')->group(base_path('routes/api/portal.php'));

    // Onboarding da clínica (abertura pública do convite + passos autenticados)
    Route::prefix('onboarding')->group(base_path('routes/api/onboarding.php'));

    // Confirmação de presença pelo link do lembrete (pública: quem autoriza é o token)
    Route::middleware('throttle:credential-exchange')->group(function (): void {
        Route::get('/appointment-confirmation', [AppointmentConfirmationController::class, 'show']);
        Route::post('/appointment-confirmation', [AppointmentConfirmationController::class, 'store']);
    });

    // Servir foto clínica via URL assinada (acesso autorizado pela assinatura).
    // Usado apenas por discos sem URL temporária nativa (dev/testes).
    Route::get('/clinical/photos/{photo}/{variant}', ClinicalPhotoController::class)
        ->middleware('signed')
        ->name('clinical.photos.serve');

    Route::get('/clinical/documents/{document}', ClientDocumentFileController::class)
        ->middleware('signed')
        ->whereUuid('document')
        ->name('clinical.documents.serve');

    Route::get('/clinical/exports/{export}', ClientExportFileController::class)
        ->middleware('signed')
        ->whereUuid('export')
        ->name('clinical.exports.serve');

    Route::get('/clinical/imports/{import}/report', ClientImportReportFileController::class)
        ->middleware('signed')
        ->whereUuid('import')
        ->name('clinical.imports.report');

    // Rotas protegidas por Passport. O teto por usuário fica no grupo, e não em
    // cada rota, para que rota nova nasça coberta.
    Route::middleware(['auth:api', 'throttle:authenticated'])->group(function () {
        Route::get('/me', [MeController::class, 'show']);
        Route::post('/me/setup-tour/complete', [SetupTourController::class, 'complete']);
        Route::middleware('throttle:email-change')->group(function (): void {
            Route::post('/me/email-change', [EmailChangeController::class, 'store']);
            Route::post('/me/email-change/resend', [EmailChangeController::class, 'resend']);
        });

        // Autorização do canal privado de tempo real, fora dos portões de acesso da clínica para que
        // o aviso chegue também com ela bloqueada. Os canais ficam em routes/channels.php.
        Route::post('/broadcasting/auth', BroadcastingAuthController::class);

        // Assinatura (billing.manage aplicada dentro do arquivo), fora dos portões de acesso da clínica
        require base_path('routes/api/billing.php');

        // O resto da API só atende clínica com o cadastro concluído; só escreve
        // enquanto o teste ou a assinatura permitem e só lê enquanto a clínica não
        // está bloqueada. As exceções (exportações, LGPD) ficam declaradas na rota.
        Route::middleware(['onboarding.completed', 'clinic.readable', 'clinic.writable'])->group(function (): void {

            // Gestão de Usuários (users.view para listar, users.manage para cadastrar, editar, excluir e reenviar o convite)
            Route::get('/users', [UserController::class, 'index'])->middleware('permission:users.view');
            Route::middleware('permission:users.manage')->group(function (): void {
                Route::post('/users', [UserController::class, 'store']);
                Route::put('/users/{user}', [UserController::class, 'update'])->whereUuid('user');
                Route::delete('/users/{user}', [UserController::class, 'destroy'])->whereUuid('user');
                Route::post('/users/{user}/resend-invite', [UserController::class, 'resendInvite'])
                    ->whereUuid('user')
                    ->middleware('throttle:invite-resend');
            });

            // Painel Administrativo (proteção dashboard.view e appointments.view-own aplicada dentro do arquivo)
            require base_path('routes/api/dashboard.php');

            // Profissionais da clínica (proteção professionals.* aplicada dentro do arquivo)
            require base_path('routes/api/professionals.php');

            // Módulo Financeiro (módulo financial do plano e permission:financial.* aplicados dentro do arquivo)
            require base_path('routes/api/financial.php');

            // Módulo de Recursos Físicos (proteção resources.manage e settings.manage-services aplicada dentro do arquivo)
            require base_path('routes/api/resources.php');

            // Configuração da Clínica (proteção settings.view-clinic e settings.manage-clinic aplicada dentro do arquivo)
            require base_path('routes/api/clinic.php');

            // Módulo de Prontuário (permissões medical-records.*)
            require base_path('routes/api/clinical.php');

            // Módulo de Agendamentos (proteção appointments.* e, nos não finalizados, medical-records.create aplicada dentro do arquivo)
            require base_path('routes/api/appointments.php');

            // Módulo de Clientes/Pacientes (proteção via permissões patients.* aplicada dentro do arquivo)
            require base_path('routes/api/clients.php');

            // Módulo de Privacidade/LGPD (papel client para o titular, privacy.manage para a execução)
            require base_path('routes/api/privacy.php');

            // Analytics e recomendação (módulo predictive_analytics do plano e analytics.view aplicados dentro do arquivo)
            require base_path('routes/api/analytics.php');

            // Matriz de permissões da equipe (proteção settings.manage-team aplicada dentro do arquivo)
            require base_path('routes/api/settings.php');
        });
    });
});
