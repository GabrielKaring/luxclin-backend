<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('retorna status 200 no health check', function () {
    $response = $this->get('/up');

    $response->assertStatus(200);
});

it('retorna JSON com código UNAUTHENTICATED em endpoints protegidos', function () {
    $response = $this->getJson('/api/v1/me');

    $response->assertStatus(401)
        ->assertJson([
            'error' => true,
            'code' => 'UNAUTHENTICATED',
        ]);
});
