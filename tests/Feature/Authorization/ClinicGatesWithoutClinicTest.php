<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Passport;

uses(RefreshDatabase::class);

const GATE_PROBE_URL = '/api/v1/portao-de-clinica-sob-teste';

function registerGateProbe(string $gate): void
{
    Route::middleware(['api', 'auth:api', $gate])
        ->get(GATE_PROBE_URL, fn (): array => ['data' => 'atravessou']);
}

it('recusa com FORBIDDEN, no próprio portão, o usuário autenticado sem clínica', function (string $gate): void {
    registerGateProbe($gate);

    Passport::actingAs(User::factory()->create(['clinic_id' => null, 'is_active' => true]));

    $this->getJson(GATE_PROBE_URL)
        ->assertForbidden()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'FORBIDDEN')
        ->assertJsonMissingPath('data');
})->with([
    'módulo do plano' => 'plan.module:financial',
    'leitura da clínica' => 'clinic.readable',
    'escrita da clínica' => 'clinic.writable',
    'cadastro inicial concluído' => 'onboarding.completed',
]);
