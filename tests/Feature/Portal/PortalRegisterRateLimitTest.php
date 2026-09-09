<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const PORTAL_REGISTER_URL = '/api/v1/portal/register';

const PORTAL_REGISTER_LIMIT_PER_MINUTE = 30;

function registerAttemptFrom(string $ip): TestResponse
{
    return test()
        ->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson(PORTAL_REGISTER_URL, []);
}

it('deixa passar as tentativas de registro da mesma origem até o teto por minuto', function (): void {
    foreach (range(1, PORTAL_REGISTER_LIMIT_PER_MINUTE) as $_) {
        registerAttemptFrom('203.0.113.5')->assertUnprocessable();
    }
});

it('recusa com 429, no envelope padronizado, a tentativa de registro que passa do teto por minuto', function (): void {
    foreach (range(1, PORTAL_REGISTER_LIMIT_PER_MINUTE) as $_) {
        registerAttemptFrom('203.0.113.5');
    }

    registerAttemptFrom('203.0.113.5')
        ->assertStatus(429)
        ->assertJsonPath('code', 'TOO_MANY_REQUESTS')
        ->assertJsonStructure(['error', 'code', 'message']);
});

it('acumula o teto por hora entre minutos distintos, mesmo respeitando o teto por minuto em cada um deles', function (): void {
    $ip = '203.0.113.6';
    test()->travelTo(now());

    foreach (range(1, PORTAL_REGISTER_LIMIT_PER_MINUTE) as $_) {
        registerAttemptFrom($ip)->assertUnprocessable();
    }

    test()->travelTo(now()->addSeconds(61));

    foreach (range(1, PORTAL_REGISTER_LIMIT_PER_MINUTE) as $_) {
        registerAttemptFrom($ip)->assertUnprocessable();
    }

    test()->travelTo(now()->addSeconds(61));

    registerAttemptFrom($ip)->assertStatus(429);
});
