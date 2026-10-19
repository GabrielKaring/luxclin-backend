<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

const AUTHENTICATED_ROUTE_THROTTLE_EXCEPTIONS = [];

/**
 * @return array<string, list<string>>
 */
function authenticatedRouteThrottleRoutes(): array
{
    $routes = [];

    foreach (Route::getRoutes() as $route) {
        $middleware = array_values(array_filter($route->gatherMiddleware(), 'is_string'));

        if (! in_array('auth:api', $middleware, true)) {
            continue;
        }

        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $routes["{$method} {$route->uri()}"] = $middleware;
        }
    }

    return $routes;
}

it('exige throttle:authenticated em toda rota com auth:api fora da lista de exceções', function (): void {
    $routes = authenticatedRouteThrottleRoutes();

    $withoutThrottle = array_keys(array_filter(
        $routes,
        fn (array $middleware, string $route): bool => ! array_key_exists($route, AUTHENTICATED_ROUTE_THROTTLE_EXCEPTIONS)
            && ! in_array('throttle:authenticated', $middleware, true),
        ARRAY_FILTER_USE_BOTH,
    ));

    expect(array_keys($routes))->toContain('GET api/v1/auth/sessions', 'DELETE api/v1/auth/sessions/{id}')
        ->and($withoutThrottle)->toBe([]);
});
