<?php

declare(strict_types=1);

use App\Enums\DataSubjectRequestStatus;
use App\Models\ClientDocument;
use App\Models\ClientNote;
use App\Models\Clinic;
use App\Models\ClinicalRecord;
use App\Models\ClinicalRecordAddendum;
use App\Models\ClinicalRecordPhoto;
use App\Models\DataSubjectRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

/**
 * Cria um prontuário do titular na clínica informada.
 */
function makeRecordFor(Clinic $clinic, User $client, User $professional): ClinicalRecord
{
    return ClinicalRecord::factory()->create([
        'clinic_id' => $clinic->id,
        'client_id' => $client->id,
        'professional_id' => $professional->id,
    ]);
}

function makeAdminFor(Clinic $clinic): User
{
    $admin = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);
    $admin->assignRole('admin');

    return $admin;
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->client = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'is_active' => true,
    ]);
    $this->client->assignRole('client');

    $this->professional = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'is_active' => true,
    ]);

    $this->admin = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'is_active' => true,
    ]);
    $this->admin->assignRole('admin');

    $this->request = DataSubjectRequest::factory()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
    ]);
});

// ─── Caminho feliz ───────────────────────────────────────────────────────────

it('POST export executa solicitação pending do tipo export e conclui como completed (admin)', function (): void {
    $record = makeRecordFor($this->clinic, $this->client, $this->professional);

    Passport::actingAs($this->admin);

    $response = $this->postJson("/api/v1/privacy/requests/{$this->request->id}/export")
        ->assertOk()
        ->assertJsonPath('data.client.id', $this->client->id)
        ->assertJsonStructure([
            'data' => [
                'client' => ['id', 'full_name'],
                'records' => [['id', 'client_id']],
            ],
        ]);

    $response->assertJsonCount(1, 'data.records');
    $response->assertJsonPath('data.records.0.id', $record->id);
    $response->assertJsonPath('data.records.0.client_id', $this->client->id);

    $this->assertDatabaseHas('data_subject_requests', [
        'id' => $this->request->id,
        'status' => DataSubjectRequestStatus::Completed->value,
        'executed_by' => $this->admin->id,
    ]);

    expect($this->request->fresh()->executed_at)->not->toBeNull();
});

it('POST export pode ser executado por um owner', function (): void {
    $owner = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    $owner->assignRole('owner');

    makeRecordFor($this->clinic, $this->client, $this->professional);

    Passport::actingAs($owner);

    $this->postJson("/api/v1/privacy/requests/{$this->request->id}/export")
        ->assertOk()
        ->assertJsonPath('data.client.id', $this->client->id);

    $this->assertDatabaseHas('data_subject_requests', [
        'id' => $this->request->id,
        'status' => DataSubjectRequestStatus::Completed->value,
        'executed_by' => $owner->id,
    ]);
});

it('POST export retorna prontuários com adendos e fotos do titular', function (): void {
    $record = makeRecordFor($this->clinic, $this->client, $this->professional);

    ClinicalRecordAddendum::factory()->create([
        'clinic_id' => $this->clinic->id,
        'clinical_record_id' => $record->id,
        'author_id' => $this->professional->id,
    ]);

    ClinicalRecordPhoto::factory()->create([
        'clinic_id' => $this->clinic->id,
        'clinical_record_id' => $record->id,
    ]);

    Passport::actingAs($this->admin);

    $this->postJson("/api/v1/privacy/requests/{$this->request->id}/export")
        ->assertOk()
        ->assertJsonCount(1, 'data.records')
        ->assertJsonCount(1, 'data.records.0.addenda')
        ->assertJsonCount(1, 'data.records.0.photos');
});

it('POST export inclui as anotações e os metadados dos documentos do titular, sem URL do arquivo', function (): void {
    ClientNote::factory()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
        'author_id' => $this->professional->id,
        'content' => 'Pele sensível a ácidos',
    ]);
    ClientNote::factory()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
        'author_id' => $this->professional->id,
        'content' => 'Anotação removida',
    ])->delete();
    ClientDocument::factory()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
        'uploaded_by' => $this->professional->id,
        'name' => 'Termo assinado',
    ]);

    $outroCliente = User::factory()->create(['clinic_id' => $this->clinic->id]);
    ClientNote::factory()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $outroCliente->id,
        'author_id' => $this->professional->id,
    ]);
    ClientDocument::factory()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $outroCliente->id,
    ]);

    Passport::actingAs($this->admin);

    $response = $this->postJson("/api/v1/privacy/requests/{$this->request->id}/export")
        ->assertOk()
        ->assertJsonCount(1, 'data.notes')
        ->assertJsonPath('data.notes.0.content', 'Pele sensível a ácidos')
        ->assertJsonPath('data.notes.0.author.id', $this->professional->id)
        ->assertJsonCount(1, 'data.documents')
        ->assertJsonPath('data.documents.0.name', 'Termo assinado')
        ->assertJsonPath('data.documents.0.category', 'consent')
        ->assertJsonPath('data.documents.0.mime_type', 'application/pdf')
        ->assertJsonPath('data.documents.0.size', 1024)
        ->assertJsonPath('data.documents.0.uploaded_by.id', $this->professional->id);

    expect($response->json('data.documents.0'))->not->toHaveKeys(['url', 'path', 'disk'])
        ->and($response->json('data.notes.0'))->not->toHaveKey('can_edit');
});

it('POST export devolve anotações e documentos vazios quando o titular não tem nenhum', function (): void {
    Passport::actingAs($this->admin);

    $this->postJson("/api/v1/privacy/requests/{$this->request->id}/export")
        ->assertOk()
        ->assertJsonPath('data.notes', [])
        ->assertJsonPath('data.documents', []);
});

// ─── Conteúdo / isolamento por titular ───────────────────────────────────────

it('POST export não inclui prontuários de outro cliente da mesma clínica', function (): void {
    $ownRecord = makeRecordFor($this->clinic, $this->client, $this->professional);

    $otherClient = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $otherRecord = makeRecordFor($this->clinic, $otherClient, $this->professional);

    Passport::actingAs($this->admin);

    $response = $this->postJson("/api/v1/privacy/requests/{$this->request->id}/export")
        ->assertOk()
        ->assertJsonCount(1, 'data.records');

    $ids = collect($response->json('data.records'))->pluck('id');

    expect($ids)->toContain($ownRecord->id)
        ->and($ids)->not->toContain($otherRecord->id);
});

// ─── Tipo divergente ─────────────────────────────────────────────────────────

it('POST export sobre solicitação de deletion retorna 422 no formato padronizado', function (): void {
    $deletion = DataSubjectRequest::factory()->deletion()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
    ]);

    Passport::actingAs($this->admin);

    $this->postJson("/api/v1/privacy/requests/{$deletion->id}/export")
        ->assertUnprocessable()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('type', 'details');

    $this->assertDatabaseHas('data_subject_requests', [
        'id' => $deletion->id,
        'status' => DataSubjectRequestStatus::Pending->value,
        'executed_by' => null,
    ]);
});

// ─── Reexecução ──────────────────────────────────────────────────────────────

it('POST export sobre solicitação já completed retorna 409 RESOURCE_CONFLICT', function (): void {
    $completed = DataSubjectRequest::factory()->completed()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
        'executed_by' => $this->admin->id,
    ]);

    Passport::actingAs($this->admin);

    $this->postJson("/api/v1/privacy/requests/{$completed->id}/export")
        ->assertStatus(409)
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'RESOURCE_CONFLICT');
});

// ─── Autorização ─────────────────────────────────────────────────────────────

it('POST export retorna 401 sem autenticação', function (): void {
    $this->postJson("/api/v1/privacy/requests/{$this->request->id}/export")
        ->assertUnauthorized();

    $this->assertDatabaseHas('data_subject_requests', [
        'id' => $this->request->id,
        'status' => DataSubjectRequestStatus::Pending->value,
    ]);
});

it('POST export retorna 403 para papéis sem permissão de execução', function (string $role): void {
    $user = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    $user->assignRole($role);

    Passport::actingAs($user);

    $this->postJson("/api/v1/privacy/requests/{$this->request->id}/export")
        ->assertForbidden();

    $this->assertDatabaseHas('data_subject_requests', [
        'id' => $this->request->id,
        'status' => DataSubjectRequestStatus::Pending->value,
        'executed_by' => null,
    ]);
})->with(['client', 'professional', 'receptionist']);

// ─── Isolamento de tenant ────────────────────────────────────────────────────

it('POST export retorna 404 ao tentar executar solicitação de outra clínica', function (): void {
    $otherClinic = Clinic::factory()->create();
    $otherClient = User::factory()->create(['clinic_id' => $otherClinic->id, 'is_active' => true]);
    $otherRequest = DataSubjectRequest::factory()->create([
        'clinic_id' => $otherClinic->id,
        'client_id' => $otherClient->id,
    ]);

    $foreignAdmin = makeAdminFor($otherClinic);

    // admin da clínica atual tenta executar solicitação da outra clínica
    Passport::actingAs($this->admin);

    $this->postJson("/api/v1/privacy/requests/{$otherRequest->id}/export")
        ->assertNotFound()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'NOT_FOUND');

    $this->assertDatabaseHas('data_subject_requests', [
        'id' => $otherRequest->id,
        'status' => DataSubjectRequestStatus::Pending->value,
        'executed_by' => null,
    ]);

    // sanidade: o admin da própria clínica consegue executá-la
    Passport::actingAs($foreignAdmin);
    $this->postJson("/api/v1/privacy/requests/{$otherRequest->id}/export")->assertOk();
});
