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
        ->assertJsonStructure(['data' => [['id', 'client_id', 'type', 'status']]])
        ->assertJsonCount(1, 'data');

    $ids = collect($response->json('data'))->pluck('id');

    expect($ids)->toContain($own->id)
        ->and($ids)->not->toContain($otherRequest->id);
});

// ─── Autorização ─────────────────────────────────────────────────────────────

it('GET /api/v1/privacy/requests retorna 403 para papéis não-client', function (string $role): void {
    $user = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    $user->assignRole($role);

    Passport::actingAs($user);

    $this->getJson('/api/v1/privacy/requests')
        ->assertForbidden();
})->with(['admin']);

it('GET /api/v1/privacy/requests mantém o payload do portal sem as chaves da visão da clínica para solicitação registrada pela clínica', function (): void {
    $registrar = User::factory()->create(['clinic_id' => $this->clinic->id]);
    DataSubjectRequest::factory()->registeredByClinic($registrar)->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
    ]);

    Passport::actingAs($this->client);

    $response = $this->getJson('/api/v1/privacy/requests')
        ->assertOk()
        ->assertJsonCount(1, 'data');

    expect(array_keys($response->json('data.0')))->toEqualCanonicalizing([
        'id', 'client_id', 'type', 'status', 'executed_by', 'executed_by_name', 'executed_at', 'created_at', 'updated_at',
    ]);
});
