<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\DataSubjectRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->client = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'is_active' => true,
    ]);
    $this->client->assignRole('client');

    $this->admin = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'is_active' => true,
    ]);
    $this->admin->assignRole('admin');
});

// ─── Caminho feliz ───────────────────────────────────────────────────────────

it('GET /api/v1/privacy/requests/clients/{client} lista as solicitações do titular informado (admin)', function (): void {
    $requests = DataSubjectRequest::factory()->count(2)->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
    ]);

    Passport::actingAs($this->admin);

    $response = $this->getJson("/api/v1/privacy/requests/clients/{$this->client->id}")
        ->assertOk()
        ->assertJsonStructure(['data' => [['id', 'client_id', 'type', 'status']]])
        ->assertJsonCount(2, 'data');

    $ids = collect($response->json('data'))->pluck('id');

    expect($ids->sort()->values()->all())
        ->toEqual($requests->pluck('id')->sort()->values()->all());
});

// ─── Isolamento de tenant ────────────────────────────────────────────────────

it('GET /api/v1/privacy/requests/clients/{client} retorna 404 ao tentar listar titular de outra clínica (sem oráculo de existência)', function (): void {
    $otherClinic = Clinic::factory()->create();
    $otherClient = User::factory()->create(['clinic_id' => $otherClinic->id, 'is_active' => true]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($otherClinic->id);
    $otherClient->assignRole('client');

    DataSubjectRequest::factory()->create([
        'clinic_id' => $otherClinic->id,
        'client_id' => $otherClient->id,
    ]);

    // admin da clínica atual tenta ler as solicitações de um titular da outra clínica
    Passport::actingAs($this->admin);

    $this->getJson("/api/v1/privacy/requests/clients/{$otherClient->id}")
        ->assertNotFound()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'NOT_FOUND');

    // sanidade: o admin da própria clínica consegue listar o titular legítimo
    Passport::actingAs($this->admin);
    $this->getJson("/api/v1/privacy/requests/clients/{$this->client->id}")->assertOk();
});

it('GET /api/v1/privacy/requests/clients/{client} retorna 404 quando o {client} existe na mesma clínica mas não tem role client', function (): void {
    $notAClient = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    $notAClient->assignRole('professional');

    Passport::actingAs($this->admin);

    $this->getJson("/api/v1/privacy/requests/clients/{$notAClient->id}")
        ->assertNotFound()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'NOT_FOUND');
});
