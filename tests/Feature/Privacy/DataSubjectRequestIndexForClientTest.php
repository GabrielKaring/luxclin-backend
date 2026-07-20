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

it('GET /api/v1/privacy/requests/clients/{client} pode ser acessado por um owner', function (): void {
    $owner = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    $owner->assignRole('owner');

    DataSubjectRequest::factory()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
    ]);

    Passport::actingAs($owner);

    $this->getJson("/api/v1/privacy/requests/clients/{$this->client->id}")
        ->assertOk()
        ->assertJsonCount(1, 'data');
});

it('GET /api/v1/privacy/requests/clients/{client} retorna o envelope {data: []} quando o titular não tem solicitações', function (): void {
    Passport::actingAs($this->admin);

    $this->getJson("/api/v1/privacy/requests/clients/{$this->client->id}")
        ->assertOk()
        ->assertExactJson(['data' => []]);
});

// ─── Isolamento de tenant ────────────────────────────────────────────────────

it('GET /api/v1/privacy/requests/clients/{client} não vaza solicitações de titular de outra clínica', function (): void {
    $otherClinic = Clinic::factory()->create();
    $otherClient = User::factory()->create(['clinic_id' => $otherClinic->id, 'is_active' => true]);
    $foreignRequest = DataSubjectRequest::factory()->create([
        'clinic_id' => $otherClinic->id,
        'client_id' => $otherClient->id,
    ]);

    // admin da clínica atual tenta ler as solicitações de um titular da outra clínica
    Passport::actingAs($this->admin);

    $response = $this->getJson("/api/v1/privacy/requests/clients/{$otherClient->id}")
        ->assertOk()
        ->assertJsonCount(0, 'data');

    $ids = collect($response->json('data'))->pluck('id');

    expect($ids)->not->toContain($foreignRequest->id);
});

// ─── Autorização ─────────────────────────────────────────────────────────────

it('GET /api/v1/privacy/requests/clients/{client} retorna 401 sem autenticação', function (): void {
    $this->getJson("/api/v1/privacy/requests/clients/{$this->client->id}")
        ->assertUnauthorized();
});

it('GET /api/v1/privacy/requests/clients/{client} retorna 403 para role:client', function (): void {
    Passport::actingAs($this->client);

    $this->getJson("/api/v1/privacy/requests/clients/{$this->client->id}")
        ->assertForbidden();
});
