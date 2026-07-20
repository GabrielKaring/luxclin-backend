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
});

// ─── Caminho feliz ───────────────────────────────────────────────────────────

it('GET /api/v1/privacy/requests retorna apenas as solicitações do próprio cliente', function (): void {
    $own = DataSubjectRequest::factory()->count(2)->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
    ]);

    Passport::actingAs($this->client);

    $response = $this->getJson('/api/v1/privacy/requests')
        ->assertOk()
        ->assertJsonStructure(['data' => [['id', 'client_id', 'type', 'status']]])
        ->assertJsonCount(2, 'data');

    $ids = collect($response->json('data'))->pluck('id');

    expect($ids->sort()->values()->all())
        ->toEqual($own->pluck('id')->sort()->values()->all());
});

it('GET /api/v1/privacy/requests ordena as solicitações da mais recente para a mais antiga', function (): void {
    $older = DataSubjectRequest::factory()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
        'created_at' => now()->subDays(2),
    ]);

    $newer = DataSubjectRequest::factory()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
        'created_at' => now()->subDay(),
    ]);

    Passport::actingAs($this->client);

    $this->getJson('/api/v1/privacy/requests')
        ->assertOk()
        ->assertJsonPath('data.0.id', $newer->id)
        ->assertJsonPath('data.1.id', $older->id);
});

it('GET /api/v1/privacy/requests retorna o envelope {data: []} vazio quando não há solicitações', function (): void {
    Passport::actingAs($this->client);

    $this->getJson('/api/v1/privacy/requests')
        ->assertOk()
        ->assertExactJson(['data' => []]);
});

// ─── Isolamento por titular ──────────────────────────────────────────────────

it('GET /api/v1/privacy/requests não expõe solicitações de outro cliente da mesma clínica', function (): void {
    $own = DataSubjectRequest::factory()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
    ]);

    $otherClient = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $otherRequest = DataSubjectRequest::factory()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $otherClient->id,
    ]);

    Passport::actingAs($this->client);

    $response = $this->getJson('/api/v1/privacy/requests')
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $ids = collect($response->json('data'))->pluck('id');

    expect($ids)->toContain($own->id)
        ->and($ids)->not->toContain($otherRequest->id);
});

// ─── Autorização ─────────────────────────────────────────────────────────────

it('GET /api/v1/privacy/requests retorna 401 sem autenticação', function (): void {
    $this->getJson('/api/v1/privacy/requests')
        ->assertUnauthorized();
});

it('GET /api/v1/privacy/requests retorna 403 para papéis não-client', function (string $role): void {
    $user = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    $user->assignRole($role);

    Passport::actingAs($user);

    $this->getJson('/api/v1/privacy/requests')
        ->assertForbidden();
})->with(['admin', 'owner', 'professional', 'receptionist']);
