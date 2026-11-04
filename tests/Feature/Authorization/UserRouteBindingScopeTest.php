<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Contracts\Routing\UrlRoutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Reflector;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const USER_BINDING_PLACEHOLDER_ID = '00000000-0000-4000-8000-000000000000';

function userBindingMember(Clinic $clinic, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

/**
 * @return list<array{0: RoutingRoute, 1: string}>
 */
function userBindingRouteParameters(): array
{
    $found = [];

    foreach (Route::getRoutes() as $route) {
        foreach ($route->signatureParameters(['subClass' => UrlRoutable::class]) as $parameter) {
            if (Reflector::getParameterClassName($parameter) === User::class) {
                $found[] = [$route, $parameter->getName()];
            }
        }
    }

    return $found;
}

function userBindingResolve(RoutingRoute $route, string $parameter, string $id): ?User
{
    $bound = clone $route;
    $uri = preg_replace('/\{[^}]+\}/', USER_BINDING_PLACEHOLDER_ID, str_replace("{{$parameter}}", $id, $route->uri()));
    $bound->bind(Request::create('/'.$uri, $route->methods()[0]));

    foreach (array_keys($bound->parameters()) as $name) {
        if ($name !== $parameter) {
            $bound->forgetParameter($name);
        }
    }

    try {
        app(Router::class)->substituteBindings($bound);
        app(Router::class)->substituteImplicitBindings($bound);
    } catch (ModelNotFoundException) {
        return null;
    }

    return $bound->parameter($parameter);
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();
    $this->otherClinic = Clinic::factory()->create();
    $this->owner = userBindingMember($this->clinic, 'owner');
    $this->ownClient = userBindingMember($this->clinic, 'client');
    $this->foreignClient = userBindingMember($this->otherClinic, 'client');
});

it('resolve todo parâmetro de rota tipado User só dentro da clínica do ator', function (): void {
    $routes = userBindingRouteParameters();
    $orphan = User::factory()->create(['clinic_id' => null]);
    $offenders = [];

    foreach ($routes as [$route, $parameter]) {
        $label = implode('|', $route->methods())." {$route->uri()} {{$parameter}}";

        Passport::actingAs($this->owner);

        if (userBindingResolve($route, $parameter, $this->ownClient->id)?->is($this->ownClient) !== true) {
            $offenders[] = "{$label}: não resolve o usuário da própria clínica";
        }

        if (userBindingResolve($route, $parameter, $this->foreignClient->id) !== null) {
            $offenders[] = "{$label}: resolve usuário de outra clínica";
        }

        Passport::actingAs($orphan);

        if (userBindingResolve($route, $parameter, $this->ownClient->id) !== null) {
            $offenders[] = "{$label}: resolve usuário para ator sem clínica";
        }
    }

    expect(array_map(fn (array $entry): string => $entry[0]->uri(), $routes))
        ->toContain('api/v1/users/{user}', 'api/v1/clients/{client}', 'api/v1/professionals/{professional}')
        ->and($offenders)->toBe([], implode("\n", $offenders));
});

it('responde 404 ao PUT de usuário de outra clínica antes de validar o corpo', function (): void {
    Passport::actingAs($this->owner);

    $this->putJson("/api/v1/users/{$this->foreignClient->id}", [])
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');
});

it('responde 404 ao ator sem clínica que pede um paciente por id', function (): void {
    Passport::actingAs(User::factory()->create(['clinic_id' => null]));

    $this->getJson("/api/v1/clients/{$this->ownClient->id}")
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');
});
