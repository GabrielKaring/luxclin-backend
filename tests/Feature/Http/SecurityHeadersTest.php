<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const SECURITY_HSTS = 'max-age=31536000; includeSubDomains';

const SECURITY_BOOM_URL = '/api/_test/security-headers-boom';

function assertSecurityHeaders(TestResponse $response): TestResponse
{
    return $response
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Referrer-Policy', 'no-referrer');
}

function securityAuthenticatedUser(): User
{
    $clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $user->assignRole('admin');

    return $user;
}

describe('cabeçalhos em toda resposta da API', function (): void {
    it('saem na rota autenticada pelo Passport', function (): void {
        Passport::actingAs(securityAuthenticatedUser());

        assertSecurityHeaders($this->getJson('/api/v1/me')->assertOk());
    });

    it('saem na resposta de erro', function (Closure $request, int $status): void {
        assertSecurityHeaders($request()->assertStatus($status));
    })->with([
        '401 sem token' => [fn () => test()->getJson('/api/v1/me'), 401],
        '404 de rota inexistente' => [fn () => test()->getJson('/api/v1/rota-que-nao-existe'), 404],
        '405 de método não permitido' => [fn () => test()->deleteJson('/api/v1/me'), 405],
        '422 de validação' => [fn () => test()->postJson('/api/v1/auth/login', []), 422],
        '401 na rota interna da feature store' => [fn () => test()->getJson('/api/internal/feature-store/procedure-propensity'), 401],
        '500 de exceção não tratada' => [function () {
            Route::middleware('api')->get(SECURITY_BOOM_URL, fn () => throw new RuntimeException('boom'));

            return test()->getJson(SECURITY_BOOM_URL);
        }, 500],
    ]);

    it('saem no 503 do modo de manutenção', function (): void {
        config(['app.maintenance.driver' => 'cache', 'app.maintenance.store' => 'array']);
        app()->maintenanceMode()->activate([]);

        try {
            assertSecurityHeaders($this->getJson('/api/v1/auth/login')->assertStatus(503));
        } finally {
            app()->maintenanceMode()->deactivate();
        }
    });
});

describe('Strict-Transport-Security', function (): void {
    it('não sai em requisição http', function (): void {
        $this->getJson('http://localhost/api/v1/me')
            ->assertHeaderMissing('Strict-Transport-Security');
    });

    it('sai em requisição https', function (): void {
        $this->getJson('https://localhost/api/v1/me')
            ->assertHeader('Strict-Transport-Security', SECURITY_HSTS);
    });

    it('não sai em http com X-Forwarded-Proto https vindo do proxy confiável', function (): void {
        $proxy = collect((array) config('app.trusted_proxies'))
            ->first(fn ($address): bool => filter_var($address, FILTER_VALIDATE_IP) !== false);

        expect($proxy)->not->toBeNull();

        $this->withServerVariables(['REMOTE_ADDR' => $proxy])
            ->withHeaders(['X-Forwarded-Proto' => 'https'])
            ->getJson('http://localhost/api/v1/me')
            ->assertHeaderMissing('Strict-Transport-Security');
    });
});

it('não aplica os cabeçalhos fora do prefixo da API', function (string $uri): void {
    $this->get('https://localhost'.$uri)
        ->assertHeaderMissing('X-Content-Type-Options')
        ->assertHeaderMissing('X-Frame-Options')
        ->assertHeaderMissing('Referrer-Policy')
        ->assertHeaderMissing('Strict-Transport-Security');
})->with(['/up', '/']);
