<?php

declare(strict_types=1);

use App\Enums\DataSubjectRequestStatus;
use App\Enums\DataSubjectRequestType;
use App\Models\Clinic;
use App\Models\DataSubjectRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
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

it('POST /api/v1/privacy/requests cria solicitação de exportação com status pending', function (): void {
    Passport::actingAs($this->client);

    $this->postJson('/api/v1/privacy/requests', ['type' => 'export'])
        ->assertCreated()
        ->assertJsonPath('data.type', DataSubjectRequestType::Export->value)
        ->assertJsonPath('data.status', DataSubjectRequestStatus::Pending->value)
        ->assertJsonPath('data.client_id', $this->client->id)
        ->assertJsonStructure(['data' => ['id', 'client_id', 'type', 'status']]);

    $this->assertDatabaseHas('data_subject_requests', [
        'client_id' => $this->client->id,
        'clinic_id' => $this->clinic->id,
        'type' => DataSubjectRequestType::Export->value,
        'status' => DataSubjectRequestStatus::Pending->value,
        'executed_by' => null,
        'executed_at' => null,
    ]);
});

it('POST /api/v1/privacy/requests cria solicitação de exclusão com status pending', function (): void {
    Passport::actingAs($this->client);

    $this->postJson('/api/v1/privacy/requests', ['type' => 'deletion'])
        ->assertCreated()
        ->assertJsonPath('data.type', DataSubjectRequestType::Deletion->value)
        ->assertJsonPath('data.status', DataSubjectRequestStatus::Pending->value);

    $this->assertDatabaseHas('data_subject_requests', [
        'client_id' => $this->client->id,
        'clinic_id' => $this->clinic->id,
        'type' => DataSubjectRequestType::Deletion->value,
        'status' => DataSubjectRequestStatus::Pending->value,
    ]);
});

it('POST /api/v1/privacy/requests registra o titular na trilha de criação da solicitação', function (): void {
    Passport::actingAs($this->client);

    $requestId = $this->postJson('/api/v1/privacy/requests', ['type' => 'export'])
        ->assertCreated()
        ->json('data.id');

    $attributes = Activity::query()
        ->where('subject_type', (new DataSubjectRequest)->getMorphClass())
        ->where('subject_id', $requestId)
        ->where('event', 'created')
        ->sole()
        ->properties['attributes'];

    expect($attributes['client_id'])->toBe($this->client->id);
});

// ─── Autorização ─────────────────────────────────────────────────────────────

it('POST /api/v1/privacy/requests retorna 401 sem autenticação', function (): void {
    $this->postJson('/api/v1/privacy/requests', ['type' => 'export'])
        ->assertUnauthorized();
});

it('POST /api/v1/privacy/requests retorna 403 para papéis não-client', function (string $role): void {
    $user = User::factory()->create(['clinic_id' => $this->clinic->id]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    $user->assignRole($role);

    Passport::actingAs($user);

    $this->postJson('/api/v1/privacy/requests', ['type' => 'export'])
        ->assertForbidden();

    $this->assertDatabaseCount('data_subject_requests', 0);
})->with(['admin', 'owner', 'professional', 'receptionist']);

// ─── Validação ───────────────────────────────────────────────────────────────

it('POST /api/v1/privacy/requests retorna 422 no formato padronizado para type ausente', function (): void {
    Passport::actingAs($this->client);

    $this->postJson('/api/v1/privacy/requests', [])
        ->assertUnprocessable()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('type', 'details');

    $this->assertDatabaseCount('data_subject_requests', 0);
});

it('POST /api/v1/privacy/requests retorna 422 para type inválido', function (): void {
    Passport::actingAs($this->client);

    $this->postJson('/api/v1/privacy/requests', ['type' => 'anonymization'])
        ->assertUnprocessable()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('type', 'details')
        ->assertJsonPath('details.type.0', 'O valor do campo type é inválido.');

    $this->assertDatabaseCount('data_subject_requests', 0);
});

// ─── Isolamento de tenant ────────────────────────────────────────────────────

it('POST /api/v1/privacy/requests ignora client_id e clinic_id enviados no payload', function (): void {
    $otherClinic = Clinic::factory()->create();
    $otherClient = User::factory()->create(['clinic_id' => $otherClinic->id]);

    Passport::actingAs($this->client);

    $response = $this->postJson('/api/v1/privacy/requests', [
        'type' => 'export',
        'client_id' => $otherClient->id,
        'clinic_id' => $otherClinic->id,
        'status' => DataSubjectRequestStatus::Completed->value,
    ])->assertCreated();

    $response->assertJsonPath('data.client_id', $this->client->id);
    $response->assertJsonPath('data.status', DataSubjectRequestStatus::Pending->value);

    $this->assertDatabaseHas('data_subject_requests', [
        'id' => $response->json('data.id'),
        'client_id' => $this->client->id,
        'clinic_id' => $this->clinic->id,
        'status' => DataSubjectRequestStatus::Pending->value,
    ]);

    $this->assertDatabaseMissing('data_subject_requests', [
        'client_id' => $otherClient->id,
    ]);
    $this->assertDatabaseMissing('data_subject_requests', [
        'clinic_id' => $otherClinic->id,
    ]);
});
