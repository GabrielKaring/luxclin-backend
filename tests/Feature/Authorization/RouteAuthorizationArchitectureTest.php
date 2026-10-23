<?php

declare(strict_types=1);

use App\Enums\PermissionName;
use App\Enums\PlanModule;
use Illuminate\Support\Facades\Route;

const ROUTE_ARCHITECTURE_ALLOWED_ROLE_GATES = ['role:client', 'role:owner'];

const ROUTE_ARCHITECTURE_ACCOUNT_AND_ROLE_ROUTES = [
    'GET api/v1/me',
    'POST api/v1/me/setup-tour/complete',
    'POST api/v1/me/email-change',
    'POST api/v1/me/email-change/resend',
    'POST api/v1/broadcasting/auth',
    'POST api/v1/auth/logout',
    'POST api/v1/auth/change-password',
    'GET api/v1/auth/sessions',
    'DELETE api/v1/auth/sessions',
    'DELETE api/v1/auth/sessions/{id}',
    'POST api/v1/onboarding/password',
    'POST api/v1/onboarding/profile',
    'POST api/v1/onboarding/clinic',
    'POST api/v1/onboarding/preferences',
    'GET api/v1/privacy/requests',
    'POST api/v1/privacy/requests',
];

/**
 * @return array<string, list<string>>
 */
function routeArchitectureApiRoutes(): array
{
    $routes = [];

    foreach (Route::getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/v1/')) {
            continue;
        }

        $middleware = array_values(array_filter($route->gatherMiddleware(), 'is_string'));

        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $routes["{$method} {$route->uri()}"] = $middleware;
        }
    }

    return $routes;
}

it('só admite gate por papel exatamente role:client ou role:owner nas rotas da API', function (): void {
    $offenders = [];

    foreach (routeArchitectureApiRoutes() as $route => $middleware) {
        $roleGates = array_filter($middleware, fn (string $entry): bool => str_starts_with($entry, 'role:'));
        $forbidden = array_diff($roleGates, ROUTE_ARCHITECTURE_ALLOWED_ROLE_GATES);

        if ($forbidden !== []) {
            $offenders[$route] = array_values($forbidden);
        }
    }

    expect(array_keys(routeArchitectureApiRoutes()))->toContain('GET api/v1/portal/profile', 'POST api/v1/onboarding/password')
        ->and($offenders)->toBe([]);
});

it('exige permission: em toda rota autenticada que não seja da própria conta, do onboarding do owner ou do titular', function (): void {
    $authenticated = array_filter(
        routeArchitectureApiRoutes(),
        fn (array $middleware): bool => in_array('auth:api', $middleware, true),
    );

    $withoutPermission = array_keys(array_filter(
        $authenticated,
        fn (array $middleware, string $route): bool => ! in_array($route, ROUTE_ARCHITECTURE_ACCOUNT_AND_ROLE_ROUTES, true)
            && array_filter($middleware, fn (string $entry): bool => str_starts_with($entry, 'permission:')) === [],
        ARRAY_FILTER_USE_BOTH,
    ));

    expect(count($authenticated))->toBeGreaterThan(count(ROUTE_ARCHITECTURE_ACCOUNT_AND_ROLE_ROUTES))
        ->and($withoutPermission)->toBe([]);
});

it('exige o plan.module do módulo antes de toda permission: de módulo pago e em toda rota autenticada do portal do paciente', function (): void {
    $guarded = [];
    $offenders = [];

    foreach (Route::getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/v1/')) {
            continue;
        }

        $middleware = array_values(array_diff(array_filter($route->gatherMiddleware(), 'is_string'), $route->excludedMiddleware()));
        $required = [];

        foreach ($middleware as $position => $entry) {
            if (! str_starts_with($entry, 'permission:')) {
                continue;
            }

            foreach (explode('|', substr($entry, strlen('permission:'))) as $name) {
                $module = PermissionName::tryFrom($name)?->planModule();

                if ($module !== null) {
                    $required[$module->value] = min($required[$module->value] ?? PHP_INT_MAX, $position);
                }
            }
        }

        if (str_starts_with($route->uri(), 'api/v1/portal/') && in_array('auth:api', $middleware, true)) {
            $firstPermission = array_key_first(array_filter($middleware, fn (string $entry): bool => str_starts_with($entry, 'permission:')));
            $required[PlanModule::ClientPortal->value] = min($required[PlanModule::ClientPortal->value] ?? PHP_INT_MAX, $firstPermission ?? PHP_INT_MAX);
        }

        foreach ($required as $module => $permissionPosition) {
            $gatePosition = array_search("plan.module:{$module}", $middleware, true);

            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $guarded[] = "{$method} {$route->uri()}";

                if ($gatePosition === false || $gatePosition > $permissionPosition) {
                    $offenders["{$method} {$route->uri()}"] = "plan.module:{$module}";
                }
            }
        }
    }

    expect($guarded)->toContain(
        'GET api/v1/commissions',
        'GET api/v1/commissions/export',
        'GET api/v1/financial/export',
        'POST api/v1/commissions/close',
        'GET api/v1/analytics/age-bands',
        'GET api/v1/portal/profile',
        'PATCH api/v1/portal/appointments/{id}/cancel',
    )->and($offenders)->toBe([]);
});
