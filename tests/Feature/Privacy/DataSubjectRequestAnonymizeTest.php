<?php

declare(strict_types=1);

use App\Enums\DataSubjectRequestStatus;
use App\Enums\DataSubjectRequestType;
use App\Models\ClientDocument;
use App\Models\ClientNote;
use App\Models\Clinic;
use App\Models\ClinicalRecord;
use App\Models\ClinicalRecordAddendum;
use App\Models\ClinicalRecordPhoto;
use App\Models\DataSubjectRequest;
use App\Models\FeatureSnapshot;
use App\Models\User;
use App\Repositories\Contracts\ClientRepositoryInterface;
use App\Repositories\Contracts\DataSubjectRequestRepositoryInterface;
use App\Repositories\Contracts\TokenRepositoryInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\FailingSessionRevocationTokenRepository;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

/**
 * Cria um prontuário do titular na clínica informada.
 */
function makeAnonRecordFor(Clinic $clinic, User $client, User $professional): ClinicalRecord
{
    return ClinicalRecord::factory()->create([
        'clinic_id' => $clinic->id,
        'client_id' => $client->id,
        'professional_id' => $professional->id,
    ]);
}

/**
 * Cria uma foto real no disco falso e devolve o model persistido.
 */
function makeAnonPhotoFor(Clinic $clinic, ClinicalRecord $record): ClinicalRecordPhoto
{
    $disk = config('clinical.disk');

    $photo = ClinicalRecordPhoto::factory()->create([
        'clinic_id' => $clinic->id,
        'clinical_record_id' => $record->id,
        'disk' => $disk,
    ]);

    Storage::disk($disk)->put($photo->path, 'conteudo-original');
    Storage::disk($disk)->put($photo->thumbnail_path, 'conteudo-thumb');

    return $photo;
}

/**
 * @return array{access_token: string, refresh_token: string}
 */
function loginAnonSubject(User $client): array
{
    PassportProxyClient::configure();
    $client->forceFill(['password' => 'SenhaTitular@2026'])->save();
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/auth/login', ['email' => $client->email, 'password' => 'SenhaTitular@2026'])
        ->assertOk()
        ->json('data');
}

function makeAnonAdminFor(Clinic $clinic): User
{
    $admin = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);
    $admin->assignRole('admin');

    return $admin;
}

beforeEach(function (): void {
    Storage::fake(config('clinical.disk'));

    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->client = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'is_active' => true,
        'cpf' => '111.222.333-44',
        'phone' => '(11) 99999-8888',
        'birth_date' => '1990-05-10',
        'gender' => 'female',
        'notes' => 'observações do titular',
        'guardian_name' => 'Responsável Legal',
        'guardian_cpf' => '555.666.777-88',
        'pending_email' => 'titular.novo@exemplo.com',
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

    $this->request = DataSubjectRequest::factory()->deletion()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
    ]);
});

// ─── Caminho feliz ───────────────────────────────────────────────────────────

it('POST anonymize executa solicitação deletion pending e conclui como completed (admin)', function (): void {
    makeAnonRecordFor($this->clinic, $this->client, $this->professional);

    Passport::actingAs($this->admin);

    $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")
        ->assertOk()
        ->assertJsonPath('data.id', $this->request->id)
        ->assertJsonPath('data.type', DataSubjectRequestType::Deletion->value)
        ->assertJsonPath('data.status', DataSubjectRequestStatus::Completed->value);

    $this->assertDatabaseHas('data_subject_requests', [
        'id' => $this->request->id,
        'status' => DataSubjectRequestStatus::Completed->value,
        'executed_by' => $this->admin->id,
    ]);

    expect($this->request->fresh()->executed_at)->not->toBeNull();
});

it('POST anonymize conclui a solicitação aberta do titular já excluído e apaga a PII dele', function (): void {
    $this->client->delete();

    Passport::actingAs($this->admin);

    $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")
        ->assertOk()
        ->assertJsonPath('data.status', DataSubjectRequestStatus::Completed->value);

    $fresh = User::withTrashed()->findOrFail($this->client->id);

    expect($fresh->name)->toBe('Titular anonimizado')
        ->and($fresh->cpf)->toBeNull()
        ->and($fresh->anonymized_at)->not->toBeNull();
});

// ─── Anonimização da PII ─────────────────────────────────────────────────────

it('POST anonymize apaga a PII do titular e marca anonymized_at', function (): void {
    Passport::actingAs($this->admin);

    $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")
        ->assertOk();

    $fresh = $this->client->fresh();

    expect($fresh->name)->toBe('Titular anonimizado')
        ->and($fresh->email)->toBe("anon-{$this->client->id}@anonimizado.invalid")
        ->and($fresh->pending_email)->toBeNull()
        ->and($fresh->cpf)->toBeNull()
        ->and($fresh->phone)->toBeNull()
        ->and($fresh->birth_date)->toBeNull()
        ->and($fresh->gender)->toBeNull()
        ->and($fresh->notes)->toBeNull()
        ->and($fresh->guardian_name)->toBeNull()
        ->and($fresh->guardian_cpf)->toBeNull()
        ->and($fresh->is_active)->toBeFalse()
        ->and($fresh->anonymized_at)->not->toBeNull();
});

// ─── Retenção dos registros clínicos ─────────────────────────────────────────

it('POST anonymize preserva os prontuários e adendos do titular', function (): void {
    $record = makeAnonRecordFor($this->clinic, $this->client, $this->professional);

    $addendum = ClinicalRecordAddendum::factory()->create([
        'clinic_id' => $this->clinic->id,
        'clinical_record_id' => $record->id,
        'author_id' => $this->professional->id,
    ]);

    Passport::actingAs($this->admin);

    $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")
        ->assertOk();

    $this->assertDatabaseHas('clinical_records', [
        'id' => $record->id,
        'client_id' => $this->client->id,
    ]);

    $this->assertDatabaseHas('clinical_record_addenda', [
        'id' => $addendum->id,
        'clinical_record_id' => $record->id,
    ]);
});

// ─── Remoção das fotos (linhas + binários) ───────────────────────────────────

it('POST anonymize remove as linhas de foto do titular e os binários do storage', function (): void {
    $record = makeAnonRecordFor($this->clinic, $this->client, $this->professional);
    $photo = makeAnonPhotoFor($this->clinic, $record);

    $disk = config('clinical.disk');
    Storage::disk($disk)->assertExists($photo->path);
    Storage::disk($disk)->assertExists($photo->thumbnail_path);

    Passport::actingAs($this->admin);

    $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")
        ->assertOk();

    $this->assertDatabaseMissing('clinical_record_photos', [
        'id' => $photo->id,
    ]);

    Storage::disk($disk)->assertMissing($photo->path);
    Storage::disk($disk)->assertMissing($photo->thumbnail_path);
});

it('POST anonymize remove a linha, o binário e o thumb da foto de prontuário excluído do titular', function (): void {
    $record = makeAnonRecordFor($this->clinic, $this->client, $this->professional);
    $photo = makeAnonPhotoFor($this->clinic, $record);
    $record->delete();

    Passport::actingAs($this->admin);

    $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")->assertOk();

    $disk = config('clinical.disk');
    $this->assertDatabaseMissing('clinical_record_photos', ['id' => $photo->id]);
    Storage::disk($disk)->assertMissing($photo->path);
    Storage::disk($disk)->assertMissing($photo->thumbnail_path);
});

it('POST anonymize não toca a foto de prontuário excluído de outro titular da mesma clínica nem de outra clínica', function (): void {
    $neighbour = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $otherClinic = Clinic::factory()->create();
    $stranger = User::factory()->create(['clinic_id' => $otherClinic->id, 'is_active' => true]);
    $strangerProfessional = User::factory()->create(['clinic_id' => $otherClinic->id, 'is_active' => true]);

    $neighbourRecord = makeAnonRecordFor($this->clinic, $neighbour, $this->professional);
    $strangerRecord = makeAnonRecordFor($otherClinic, $stranger, $strangerProfessional);
    $photos = [makeAnonPhotoFor($this->clinic, $neighbourRecord), makeAnonPhotoFor($otherClinic, $strangerRecord)];
    $neighbourRecord->delete();
    $strangerRecord->delete();

    Passport::actingAs($this->admin);

    $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")->assertOk();

    $disk = config('clinical.disk');

    foreach ($photos as $photo) {
        $this->assertDatabaseHas('clinical_record_photos', ['id' => $photo->id]);
        Storage::disk($disk)->assertExists($photo->path);
        Storage::disk($disk)->assertExists($photo->thumbnail_path);
    }
});

it('POST anonymize remove os documentos do titular e os binários, sem tocar os de outro paciente', function (): void {
    $disk = config('clinical.disk');
    $sibling = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);

    $documento = ClientDocument::factory()->create(['clinic_id' => $this->clinic->id, 'client_id' => $this->client->id]);
    $alheio = ClientDocument::factory()->create(['clinic_id' => $this->clinic->id, 'client_id' => $sibling->id]);
    Storage::disk($disk)->put($documento->path, '%PDF-1.4');
    Storage::disk($disk)->put($alheio->path, '%PDF-1.4');

    Passport::actingAs($this->admin);

    $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")->assertOk();

    $this->assertDatabaseMissing('client_documents', ['id' => $documento->id]);
    Storage::disk($disk)->assertMissing($documento->path);

    $this->assertDatabaseHas('client_documents', ['id' => $alheio->id]);
    Storage::disk($disk)->assertExists($alheio->path);
});

it('POST anonymize apaga foto, miniatura e documento do titular gravados na chave anterior à pasta por clínica', function (): void {
    $disk = config('clinical.disk');
    $record = makeAnonRecordFor($this->clinic, $this->client, $this->professional);
    $photo = ClinicalRecordPhoto::factory()->create([
        'clinic_id' => $this->clinic->id,
        'clinical_record_id' => $record->id,
        'disk' => $disk,
        'path' => "clinical-records/{$record->id}/".fake()->uuid().'.jpg',
        'thumbnail_path' => "clinical-records/{$record->id}/thumb_".fake()->uuid().'.jpg',
    ]);
    $documento = ClientDocument::factory()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
        'path' => "client-documents/{$this->client->id}/".fake()->uuid().'.pdf',
    ]);
    $chaves = [$photo->path, $photo->thumbnail_path, $documento->path];
    foreach ($chaves as $chave) {
        Storage::disk($disk)->put($chave, 'conteudo-legado');
    }

    Passport::actingAs($this->admin);

    $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")->assertOk();

    $this->assertDatabaseMissing('clinical_record_photos', ['id' => $photo->id]);
    $this->assertDatabaseMissing('client_documents', ['id' => $documento->id]);
    Storage::disk($disk)->assertMissing($chaves);
});

it('POST anonymize preserva as anotações clínicas do titular', function (): void {
    $nota = ClientNote::factory()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
        'author_id' => $this->professional->id,
    ]);

    Passport::actingAs($this->admin);

    $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")->assertOk();

    $this->assertDatabaseHas('client_notes', ['id' => $nota->id, 'deleted_at' => null]);
});

// ─── Atomicidade / sem órfãos ────────────────────────────────────────────────

it('POST anonymize preserva fotos (linhas e binários) e não conclui a solicitação se a anonimização falhar no meio da transação', function (): void {
    $record = makeAnonRecordFor($this->clinic, $this->client, $this->professional);
    $photo = makeAnonPhotoFor($this->clinic, $record);

    $disk = config('clinical.disk');

    $mock = Mockery::mock(ClientRepositoryInterface::class);
    $mock->shouldReceive('anonymize')->once()->andThrow(new RuntimeException('falha simulada no meio da transação'));
    $this->app->instance(ClientRepositoryInterface::class, $mock);

    Passport::actingAs($this->admin);

    $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")
        ->assertStatus(500);

    // solicitação continua pendente, sem executor
    $this->assertDatabaseHas('data_subject_requests', [
        'id' => $this->request->id,
        'status' => DataSubjectRequestStatus::Pending->value,
        'executed_by' => null,
    ]);

    // titular não foi anonimizado (rollback da transação)
    expect($this->client->fresh()->cpf)->not->toBeNull();

    // linha da foto preservada e binários continuam no storage — nenhum órfão
    $this->assertDatabaseHas('clinical_record_photos', [
        'id' => $photo->id,
    ]);
    Storage::disk($disk)->assertExists($photo->path);
    Storage::disk($disk)->assertExists($photo->thumbnail_path);
});

it('POST anonymize revoga as sessões do titular, que não acessa com o token antigo nem renova', function (): void {
    $session = loginAnonSubject($this->client);

    Passport::actingAs($this->admin);
    $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")->assertOk();

    app('auth')->forgetGuards();

    $this->withToken($session['access_token'])->getJson('/api/v1/me')
        ->assertUnauthorized()
        ->assertJsonPath('code', 'UNAUTHENTICATED');

    $this->withoutToken()->postJson('/api/v1/auth/refresh', ['refresh_token' => $session['refresh_token']])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'INVALID_CREDENTIALS');
});

it('POST anonymize não anonimiza nem conclui a solicitação se a revogação das sessões falhar', function (): void {
    $name = $this->client->name;
    $this->app->bind(TokenRepositoryInterface::class, FailingSessionRevocationTokenRepository::class);

    Passport::actingAs($this->admin);

    $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")->assertServerError();

    $fresh = $this->client->fresh();

    expect($fresh->anonymized_at)->toBeNull()
        ->and($fresh->name)->toBe($name)
        ->and($this->request->fresh()->status)->toBe(DataSubjectRequestStatus::Pending);
});

// ─── Purga da feature store ──────────────────────────────────────────────────

it('POST anonymize apaga os snapshots da feature store do titular', function (): void {
    FeatureSnapshot::factory()->for($this->clinic)->create([
        'client_id' => $this->client->id,
        'feature_date' => '2026-05-10',
    ]);

    Passport::actingAs($this->admin);

    $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")
        ->assertOk()
        ->assertJsonPath('data.status', DataSubjectRequestStatus::Completed->value);

    expect(FeatureSnapshot::query()->withoutGlobalScopes()->where('client_id', $this->client->id)->count())->toBe(0);
});

it('POST anonymize preserva os snapshots se um passo posterior da transação falhar', function (): void {
    $snapshot = FeatureSnapshot::factory()->for($this->clinic)->create([
        'client_id' => $this->client->id,
        'feature_date' => '2026-05-10',
    ]);

    $mock = Mockery::mock(DataSubjectRequestRepositoryInterface::class);
    $mock->shouldReceive('clearNotesForClient')->once()->with($this->client->id);
    $mock->shouldReceive('markExecuted')->once()->andThrow(new RuntimeException('falha simulada após a purga'));
    $this->app->instance(DataSubjectRequestRepositoryInterface::class, $mock);

    Passport::actingAs($this->admin);

    $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")
        ->assertStatus(500);

    $this->assertDatabaseHas('ml_feature_snapshots', ['id' => $snapshot->id]);
});

it('POST anonymize não toca snapshots de outro cliente, nem da mesma clínica nem de outra', function (): void {
    $otherClinic = Clinic::factory()->create();
    $otherClinicClient = User::factory()->create(['clinic_id' => $otherClinic->id, 'is_active' => true]);
    $otherClinicSnapshot = FeatureSnapshot::factory()->for($otherClinic)->create([
        'client_id' => $otherClinicClient->id,
        'feature_date' => '2026-05-10',
    ]);

    $siblingClient = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $siblingSnapshot = FeatureSnapshot::factory()->for($this->clinic)->create([
        'client_id' => $siblingClient->id,
        'feature_date' => '2026-05-10',
    ]);

    Passport::actingAs($this->admin);

    $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")
        ->assertOk();

    $this->assertDatabaseHas('ml_feature_snapshots', ['id' => $otherClinicSnapshot->id]);
    $this->assertDatabaseHas('ml_feature_snapshots', ['id' => $siblingSnapshot->id]);
});

it('depois de anonimizado, a rota interna da feature store devolve 404 para o titular', function (): void {
    $internalToken = 'internal-feature-store-secret-token';
    config(['ml.internal_token' => $internalToken]);

    FeatureSnapshot::factory()->for($this->clinic)->create([
        'client_id' => $this->client->id,
        'feature_date' => '2026-05-10',
    ]);

    Passport::actingAs($this->admin);

    $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")
        ->assertOk();

    $this->getJson("/api/internal/feature-store/clients/{$this->client->id}", [
        'Authorization' => 'Bearer '.$internalToken,
        'X-Tenant-Id' => $this->clinic->id,
    ])->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
});

// ─── Guardas de tipo/estado ──────────────────────────────────────────────────

it('POST anonymize sobre solicitação de export retorna 422 no formato padronizado', function (): void {
    $export = DataSubjectRequest::factory()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
    ]);

    Passport::actingAs($this->admin);

    $this->postJson("/api/v1/privacy/requests/{$export->id}/anonymize")
        ->assertUnprocessable()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('type', 'details');

    $this->assertDatabaseHas('data_subject_requests', [
        'id' => $export->id,
        'status' => DataSubjectRequestStatus::Pending->value,
        'executed_by' => null,
    ]);
});

it('POST anonymize sobre solicitação já completed retorna 409 RESOURCE_CONFLICT', function (): void {
    $completed = DataSubjectRequest::factory()->deletion()->completed()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
        'executed_by' => $this->admin->id,
    ]);

    Passport::actingAs($this->admin);

    $this->postJson("/api/v1/privacy/requests/{$completed->id}/anonymize")
        ->assertStatus(409)
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'RESOURCE_CONFLICT');
});

// ─── Isolamento de tenant ────────────────────────────────────────────────────

it('POST anonymize retorna 404 ao tentar executar solicitação de outra clínica', function (): void {
    $otherClinic = Clinic::factory()->create();
    $otherClient = User::factory()->create(['clinic_id' => $otherClinic->id, 'is_active' => true]);
    $otherRequest = DataSubjectRequest::factory()->deletion()->create([
        'clinic_id' => $otherClinic->id,
        'client_id' => $otherClient->id,
    ]);

    $foreignAdmin = makeAnonAdminFor($otherClinic);

    // admin da clínica atual tenta executar solicitação da outra clínica
    Passport::actingAs($this->admin);

    $this->postJson("/api/v1/privacy/requests/{$otherRequest->id}/anonymize")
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
    $this->postJson("/api/v1/privacy/requests/{$otherRequest->id}/anonymize")->assertOk();
});
