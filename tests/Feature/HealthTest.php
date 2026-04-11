<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('GET /api/health retorna 200 com status ok', function (): void {
    $this->getJson('/api/health')
        ->assertOk()
        ->assertJsonStructure(['status', 'timestamp', 'services' => ['database']])
        ->assertJson(['status' => 'ok', 'services' => ['database' => 'ok']]);
});
