<?php

declare(strict_types=1);

use App\Exceptions\AppointmentConfirmationException;
use App\Exceptions\EmailChangeException;
use App\Exceptions\MailConfigurationException;
use App\Exceptions\MlServiceUnavailableException;
use App\Exceptions\PaymentGatewayUnavailableException;
use App\Exceptions\PlanModuleUnavailableException;
use App\Exceptions\ResourceConflictException;
use App\Http\Middleware\EnsureClinicReadable;
use App\Http\Middleware\EnsureClinicWritable;
use App\Http\Middleware\EnsureFeatureStoreToken;
use App\Http\Middleware\EnsureOnboardingCompleted;
use App\Http\Middleware\EnsurePlanModule;
use App\Http\Middleware\ForceJsonResponse;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetPermissionTeamId;
use App\Services\Observability\RateLimitReporter;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use League\OAuth2\Server\Exception\OAuthServerException;
use Sentry\Laravel\Integration;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::middleware('internal')
                ->prefix('api/internal')
                ->group(base_path('routes/api/internal.php'));
        },
    )
    ->booted(static function (): void {
        require base_path('routes/channels.php');
    })
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(SecurityHeaders::class);

        $middleware->api(prepend: [
            ForceJsonResponse::class,
        ]);

        $middleware->api(append: [
            SetPermissionTeamId::class,
        ]);

        $middleware->group('internal', [
            ForceJsonResponse::class,
        ]);

        $middleware->alias([
            'feature-store.token' => EnsureFeatureStoreToken::class,
            'onboarding.completed' => EnsureOnboardingCompleted::class,
            'clinic.readable' => EnsureClinicReadable::class,
            'clinic.writable' => EnsureClinicWritable::class,
            'plan.module' => EnsurePlanModule::class,
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        Integration::handles($exceptions);

        $exceptions->dontReport([
            ResourceConflictException::class,
            EmailChangeException::class,
            AppointmentConfirmationException::class,
            PlanModuleUnavailableException::class,
        ]);

        $exceptions->dontReportWhen(static fn (Throwable $e): bool => $e instanceof PaymentGatewayUnavailableException && ($e->concurrent || $e->awaitingConfirmation));

        $exceptions->dontReportWhen(static fn (Throwable $e): bool => $e instanceof OAuthServerException && $e->getErrorType() === 'access_denied');

        $isApi = static fn (Request $r): bool => $r->is('api/*') || $r->expectsJson();

        $forbidden = static fn (): JsonResponse => response()->json([
            'error' => true,
            'code' => 'FORBIDDEN',
            'message' => 'Acesso negado.',
        ], 403);

        $exceptions->render(function (ValidationException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return response()->json([
                    'error' => true,
                    'code' => 'VALIDATION_ERROR',
                    'message' => 'Os dados fornecidos são inválidos.',
                    'details' => $e->errors(),
                ], 422);
            }
        });

        $exceptions->render(function (ResourceConflictException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return response()->json(array_filter([
                    'error' => true,
                    'code' => 'RESOURCE_CONFLICT',
                    'message' => $e->getMessage(),
                    'conflict' => $e->conflict?->value,
                    'resource' => $e->resource?->toArray(),
                    'suggestions' => $e->suggestions,
                    'appointments_count' => $e->appointmentsCount,
                ], static fn ($value): bool => $value !== null), 409);
            }
        });

        $exceptions->render(function (EmailChangeException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return response()->json([
                    'error' => true,
                    'code' => $e->failure->value,
                    'message' => $e->getMessage(),
                ], 422);
            }
        });

        $exceptions->render(function (AppointmentConfirmationException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return response()->json([
                    'error' => true,
                    'code' => $e->failure->value,
                    'message' => $e->getMessage(),
                ], 422);
            }
        });

        $exceptions->render(function (MailConfigurationException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return response()->json([
                    'error' => true,
                    'code' => 'MAIL_CONFIGURATION_ERROR',
                    'message' => $e->getMessage(),
                ], 500);
            }
        });

        $exceptions->render(function (PlanModuleUnavailableException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return response()->json([
                    'error' => true,
                    'code' => 'PLAN_UPGRADE_REQUIRED',
                    'message' => 'Este recurso não faz parte do plano atual da clínica.',
                    'module' => $e->module->value,
                    'required_plan' => $e->requiredPlan()->value,
                ], 403);
            }
        });

        $exceptions->render(function (MlServiceUnavailableException $_, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return response()->json([
                    'error' => true,
                    'code' => 'SERVICE_UNAVAILABLE',
                    'message' => 'O serviço de recomendação está indisponível. Tente novamente em instantes.',
                ], 503);
            }
        });

        $exceptions->render(function (PaymentGatewayUnavailableException $_, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return response()->json([
                    'error' => true,
                    'code' => 'SERVICE_UNAVAILABLE',
                    'message' => 'O pagamento está indisponível no momento. Tente novamente em instantes.',
                ], 503);
            }
        });

        $exceptions->render(function (ThrottleRequestsException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                app(RateLimitReporter::class)->report($request);

                $isClientsExport = in_array('throttle:clients-export', $request->route()?->gatherMiddleware() ?? [], true);

                return response()->json([
                    'error' => true,
                    'code' => 'TOO_MANY_REQUESTS',
                    'message' => $isClientsExport
                        ? 'Muitas exportações seguidas. Tente de novo em alguns minutos.'
                        : 'Muitas tentativas. Aguarde alguns instantes e tente de novo.',
                ], 429, array_intersect_key($e->getHeaders(), array_flip(['Retry-After'])));
            }
        });

        $exceptions->render(function (HttpExceptionInterface $e, Request $request) use ($isApi) {
            if ($isApi($request) && $e->getStatusCode() === 404) {
                return response()->json([
                    'error' => true,
                    'code' => 'NOT_FOUND',
                    'message' => 'Recurso não encontrado.',
                ], 404);
            }
        });

        $exceptions->render(function (AuthenticationException $_, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return response()->json([
                    'error' => true,
                    'code' => 'UNAUTHENTICATED',
                    'message' => 'Não autenticado.',
                ], 401);
            }
        });

        $exceptions->render(function (AccessDeniedHttpException $_, Request $request) use ($isApi, $forbidden) {
            if ($isApi($request)) {
                return $forbidden();
            }
        });

        $exceptions->render(function (UnauthorizedException $_, Request $request) use ($isApi, $forbidden) {
            if ($isApi($request)) {
                return $forbidden();
            }
        });
    })
    ->create();
