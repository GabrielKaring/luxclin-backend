<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('retorna 404 em HTML na raiz quando a requisição não pede JSON', function () {
    $response = $this->get('/');

    $response->assertNotFound();
    expect($response->headers->get('Content-Type'))->toContain('text/html');
});

it('retorna o envelope padrão de erro em JSON na raiz quando a requisição pede JSON', function () {
    $response = $this->getJson('/');

    $response->assertNotFound()
        ->assertJson([
            'error' => true,
            'code' => 'NOT_FOUND',
        ]);
});
