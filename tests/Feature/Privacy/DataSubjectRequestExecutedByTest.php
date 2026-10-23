<?php

declare(strict_types=1);

use App\Enums\DataSubjectRequestStatus;
use App\Models\Clinic;
use App\Models\DataSubjectRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake(config('clinical.disk'));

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
        'name' => 'Dra. Executora',
    ]);
    $this->admin->assignRole('admin');
});

// ─── Solicitação pendente: executor ainda não definido ───────────────────────

it('index do cliente expõe os campos de executor e traz null enquanto pendente', function (): void {
    DataSubjectRequest::factory()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
    ]);

    Passport::actingAs($this->client);

    $this->getJson('/api/v1/privacy/requests')
        ->assertOk()
        ->assertJsonStructure(['data' => [['id', 'executed_by', 'executed_by_name']]])
        ->assertJsonPath('data.0.executed_by', null)
        ->assertJsonPath('data.0.executed_by_name', null);
});

// ─── Após anonimização: executor preenchido na resposta ──────────────────────

it('anonymize devolve executed_by com o id e executed_by_name com o nome do executor', function (): void {
    $request = DataSubjectRequest::factory()->deletion()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
    ]);

    Passport::actingAs($this->admin);

    $this->postJson("/api/v1/privacy/requests/{$request->id}/anonymize")
        ->assertOk()
        ->assertJsonPath('data.status', DataSubjectRequestStatus::Completed->value)
        ->assertJsonPath('data.executed_by', $this->admin->id)
        ->assertJsonPath('data.executed_by_name', $this->admin->name);
});

// ─── Listagem: executada mostra o executor, pendente mostra null ─────────────

it('indexForClient mostra executed_by_name preenchido na executada e null na pendente', function (): void {
    $pending = DataSubjectRequest::factory()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
        'created_at' => now()->subDay(),
    ]);

    $executed = DataSubjectRequest::factory()->deletion()->completed()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
        'executed_by' => $this->admin->id,
        'created_at' => now(),
    ]);

    Passport::actingAs($this->admin);

    $response = $this->getJson("/api/v1/privacy/requests/clients/{$this->client->id}")
        ->assertOk()
        ->assertJsonCount(2, 'data');

    $byId = collect($response->json('data'))->keyBy('id');

    expect($byId[$executed->id]['executed_by'])->toBe($this->admin->id)
        ->and($byId[$executed->id]['executed_by_name'])->toBe($this->admin->name)
        ->and($byId[$pending->id]['executed_by'])->toBeNull()
        ->and($byId[$pending->id]['executed_by_name'])->toBeNull();
});

// ─── Exportação executada popula o executor (observável via listagem) ─────────

it('export executado popula executed_by, visível na listagem do titular', function (): void {
    $request = DataSubjectRequest::factory()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
    ]);

    Passport::actingAs($this->admin);

    $this->postJson("/api/v1/privacy/requests/{$request->id}/export")
        ->assertOk();

    $response = $this->getJson("/api/v1/privacy/requests/clients/{$this->client->id}")
        ->assertOk();

    $row = collect($response->json('data'))->firstWhere('id', $request->id);

    expect($row['status'])->toBe(DataSubjectRequestStatus::Completed->value)
        ->and($row['executed_by'])->toBe($this->admin->id)
        ->and($row['executed_by_name'])->toBe($this->admin->name);
});

it('anonymize devolve a visão da clínica com origem, autor e nome de quem registrou a solicitação', function (): void {
    $registrar = User::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Recepção Que Registrou']);
    $request = DataSubjectRequest::factory()->deletion()->registeredByClinic($registrar)->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
    ]);

    Passport::actingAs($this->admin);

    $this->postJson("/api/v1/privacy/requests/{$request->id}/anonymize")
        ->assertOk()
        ->assertJsonPath('data.origin', 'clinic')
        ->assertJsonPath('data.registered_by', $registrar->id)
        ->assertJsonPath('data.registered_by_name', 'Recepção Que Registrou')
        ->assertJsonPath('data.channel', 'phone')
        ->assertJsonPath('data.executed_by_name', $this->admin->name);
});

it('anonymize devolve o nome de quem registrou a solicitação mesmo depois que essa pessoa foi excluída', function (): void {
    $registrar = User::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Recepção Já Excluída']);
    $request = DataSubjectRequest::factory()->deletion()->registeredByClinic($registrar)->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
    ]);
    $registrar->delete();

    Passport::actingAs($this->admin);

    $this->postJson("/api/v1/privacy/requests/{$request->id}/anonymize")
        ->assertOk()
        ->assertJsonPath('data.registered_by', $registrar->id)
        ->assertJsonPath('data.registered_by_name', 'Recepção Já Excluída');
});
