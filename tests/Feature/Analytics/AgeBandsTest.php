<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Passport;

uses(RefreshDatabase::class);

describe('GET /api/v1/analytics/age-bands', function (): void {
    it('lista as faixas que recebem recomendação, em ordem crescente e sem 0-17', function (string $role): void {
        Passport::actingAs(propensityMember($role));

        $this->getJson('/api/v1/analytics/age-bands')
            ->assertOk()
            ->assertExactJson(['data' => ['18-24', '25-34', '35-44', '45-54', '55-64', '65+']]);
    })->with(['admin', 'owner']);

    it('recusa quem não é admin nem owner', function (string $role): void {
        Passport::actingAs(propensityMember($role));

        $this->getJson('/api/v1/analytics/age-bands')->assertForbidden();
    })->with(['professional', 'receptionist', 'client']);

    it('exige autenticação', function (): void {
        $this->getJson('/api/v1/analytics/age-bands')->assertUnauthorized();
    });

    it('responde sem nenhuma chamada HTTP de saída', function (): void {
        Http::fake();
        Passport::actingAs(propensityMember('admin'));

        $this->getJson('/api/v1/analytics/age-bands')->assertOk();

        Http::assertNothingSent();
    });
});
