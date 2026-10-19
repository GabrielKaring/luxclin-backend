<?php

declare(strict_types=1);

use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * @return array<string, array{method: string, uri: string}>
 */
function unauthenticatedRouteTable(): array
{
    $routes = [];

    foreach (Route::getRoutes() as $route) {
        $middleware = array_filter($route->gatherMiddleware(), 'is_string');

        if (array_intersect(['auth:api', 'throttle:authenticated'], $middleware) === []) {
            continue;
        }

        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $routes["{$method} {$route->uri()}"] = ['method' => $method, 'uri' => unauthenticatedRouteUrl($route)];
        }
    }

    return $routes;
}

function unauthenticatedRouteUrl(RouteDefinition $route): string
{
    return '/'.preg_replace_callback('/\{(\w+)\??\}/', function (array $parameter) use ($route): string {
        $pattern = $route->wheres[$parameter[1]] ?? null;
        $candidates = [(string) Str::uuid(), '1', ...explode('|', (string) $pattern)];

        return Arr::first($candidates, fn (string $value): bool => $pattern === null || preg_match("/^{$pattern}$/", $value) === 1);
    }, $route->uri());
}

it('responde 401 UNAUTHENTICATED no envelope de erro a toda rota autenticada chamada sem token', function (): void {
    $routes = unauthenticatedRouteTable();
    $offenders = [];

    foreach ($routes as $key => $route) {
        $response = $this->json($route['method'], $route['uri']);

        if ($response->status() !== 401 || $response->json() !== ['error' => true, 'code' => 'UNAUTHENTICATED', 'message' => 'Não autenticado.']) {
            $offenders[$key] = $response->status().' '.$response->getContent();
        }
    }

    expect(array_keys($routes))->toContain(
        'GET api/v1/me',
        'POST api/v1/auth/logout',
        'POST api/v1/onboarding/password',
        'GET api/v1/portal/profile',
        'POST api/v1/billing/checkout',
        'GET api/v1/clients/{client}',
        'GET api/v1/commissions/export',
    )->and($offenders)->toBe([]);
});
