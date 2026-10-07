<?php

declare(strict_types=1);

use Illuminate\Testing\TestResponse;

const CORS_FRONTEND_ORIGIN = 'https://app.luxclin.test';

const CORS_SECOND_ORIGIN = 'https://outra.luxclin.test';

const CORS_FOREIGN_ORIGIN = 'https://evil.example';

function corsPreflight(string $uri, string $origin): TestResponse
{
    return test()->call('OPTIONS', $uri, server: [
        'HTTP_ORIGIN' => $origin,
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
    ]);
}

describe('preflight em rota da API', function (): void {
    it('devolve a origem listada e não libera credenciais', function (): void {
        config()->set('cors.allowed_origins', [CORS_FRONTEND_ORIGIN, CORS_SECOND_ORIGIN]);

        corsPreflight('/api/v1/auth/login', CORS_SECOND_ORIGIN)
            ->assertHeader('Access-Control-Allow-Origin', CORS_SECOND_ORIGIN)
            ->assertHeaderMissing('Access-Control-Allow-Credentials');
    });

    it('não devolve Access-Control-Allow-Origin para origem fora de uma lista com várias origens', function (): void {
        config()->set('cors.allowed_origins', [CORS_FRONTEND_ORIGIN, CORS_SECOND_ORIGIN]);

        corsPreflight('/api/v1/auth/login', CORS_FOREIGN_ORIGIN)
            ->assertHeaderMissing('Access-Control-Allow-Origin');
    });

    it('com uma única origem configurada, responde a origem estranha com a origem configurada e não com a dela', function (): void {
        config()->set('cors.allowed_origins', [CORS_FRONTEND_ORIGIN]);

        corsPreflight('/api/v1/auth/login', CORS_FOREIGN_ORIGIN)
            ->assertHeader('Access-Control-Allow-Origin', CORS_FRONTEND_ORIGIN);
    });
});

it('não aplica CORS a rota fora do prefixo da API', function (): void {
    config()->set('cors.allowed_origins', [CORS_FRONTEND_ORIGIN, CORS_SECOND_ORIGIN]);

    corsPreflight('/up', CORS_FRONTEND_ORIGIN)
        ->assertHeaderMissing('Access-Control-Allow-Origin');
});
