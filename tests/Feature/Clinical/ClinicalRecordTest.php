<?php

declare(strict_types=1);

use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\ClinicalRecord;
use App\Models\Procedure;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

function makeMember(string $clinicId, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    $user = User::factory()->create(['clinic_id' => $clinicId, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

function makeAppointment(Clinic $clinic, User $professional, User $client, Procedure $procedure, string $status): Appointment
{
    return Appointment::factory()->create([
        'clinic_id' => $clinic->id,
        'client_id' => $client->id,
        'professional_id' => $professional->id,
        'procedure_id' => $procedure->id,
        'status' => $status,
    ]);
}

beforeEach(function (): void {
    // Prontuário usa disco S3-compatible; em teste usamos um disco falso.
    config(['clinical.disk' => 'clinical']);
    Storage::fake('clinical');

    $this->clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->admin = makeMember($this->clinic->id, 'admin');
    $this->professional = makeMember($this->clinic->id, 'professional');
    $this->otherProfessional = makeMember($this->clinic->id, 'professional');
    $this->receptionist = makeMember($this->clinic->id, 'receptionist');

    $this->client = makeMember($this->clinic->id, 'client');
    $this->procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'duration_minutes' => 60]);

    $this->appointment = makeAppointment(
        $this->clinic,
        $this->professional,
        $this->client,
        $this->procedure,
        Appointment::STATUS_IN_PROGRESS,
    );
});

// ─── Criação (CA01, RN01) ────────────────────────────────────────────────────

it('profissional cria prontuário quando o atendimento está in_progress', function (): void {
    Passport::actingAs($this->professional);

    $this->postJson("/api/v1/appointments/{$this->appointment->id}/records", [
        'notes' => 'Evolução: paciente sem intercorrências.',
        'skin_observations' => ['hidratada'],
        'applied_products' => ['Vitamina C'],
    ])
        ->assertCreated()
        ->assertJsonPath('data.status', ClinicalRecord::STATUS_DRAFT)
        ->assertJsonPath('data.applied_products.0', 'Vitamina C');

    $this->assertDatabaseHas('clinical_records', [
        'appointment_id' => $this->appointment->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
    ]);
});

it('não cria prontuário quando o atendimento ainda está pendente (RN01)', function (): void {
    $pending = makeAppointment($this->clinic, $this->professional, $this->client, $this->procedure, Appointment::STATUS_PENDING);

    Passport::actingAs($this->professional);

    $this->postJson("/api/v1/appointments/{$pending->id}/records", ['notes' => 'x'])
        ->assertStatus(422);
});

it('profissional não cria prontuário de atendimento que não conduziu', function (): void {
    $foreign = makeAppointment($this->clinic, $this->otherProfessional, $this->client, $this->procedure, Appointment::STATUS_IN_PROGRESS);

    Passport::actingAs($this->professional);

    $this->postJson("/api/v1/appointments/{$foreign->id}/records", ['notes' => 'x'])
        ->assertNotFound();
});

it('admin cria prontuário de qualquer atendimento da clínica', function (): void {
    $foreign = makeAppointment($this->clinic, $this->otherProfessional, $this->client, $this->procedure, Appointment::STATUS_COMPLETED);

    Passport::actingAs($this->admin);

    $this->postJson("/api/v1/appointments/{$foreign->id}/records", ['notes' => 'Registro pelo admin.'])
        ->assertCreated();
});

it('recepcionista não tem permissão de criar prontuário (403)', function (): void {
    Passport::actingAs($this->receptionist);

    $this->postJson("/api/v1/appointments/{$this->appointment->id}/records", ['notes' => 'x'])
        ->assertForbidden();
});

it('não acessa atendimento de outra clínica (404)', function (): void {
    $otherClinic = Clinic::factory()->create();
    $otherPro = makeMember($otherClinic->id, 'professional');
    $otherClient = makeMember($otherClinic->id, 'client');
    $otherProc = Procedure::factory()->create(['clinic_id' => $otherClinic->id]);
    $foreign = makeAppointment($otherClinic, $otherPro, $otherClient, $otherProc, Appointment::STATUS_IN_PROGRESS);

    Passport::actingAs($this->admin);

    $this->postJson("/api/v1/appointments/{$foreign->id}/records", ['notes' => 'x'])
        ->assertNotFound();
});

// ─── Fotos (CA02) ────────────────────────────────────────────────────────────

it('anexa fotos before/after ao prontuário e grava no storage', function (): void {
    $record = ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $this->appointment->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
    ]);

    Passport::actingAs($this->professional);

    $this->postJson("/api/v1/appointments/{$this->appointment->id}/records/{$record->id}/photos", [
        'type' => 'before',
        'photos' => [
            UploadedFile::fake()->image('a.jpg'),
            UploadedFile::fake()->image('b.png'),
        ],
    ])
        ->assertCreated()
        ->assertJsonCount(2, 'data.photos');

    $photos = $record->photos()->get();
    expect($photos)->toHaveCount(2);

    foreach ($photos as $photo) {
        Storage::disk('clinical')->assertExists($photo->path);
        expect($photo->type)->toBe('before');
    }
});

it('rejeita upload acima de 10 fotos', function (): void {
    $record = ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $this->appointment->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
    ]);

    $photos = collect(range(1, 11))->map(fn ($i) => UploadedFile::fake()->image("f{$i}.jpg"))->all();

    Passport::actingAs($this->professional);

    $this->postJson("/api/v1/appointments/{$this->appointment->id}/records/{$record->id}/photos", [
        'type' => 'after',
        'photos' => $photos,
    ])->assertStatus(422);
});

it('rejeita upload de arquivo que não é imagem', function (): void {
    $record = ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $this->appointment->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
    ]);

    Passport::actingAs($this->professional);

    $this->postJson("/api/v1/appointments/{$this->appointment->id}/records/{$record->id}/photos", [
        'type' => 'before',
        'photos' => [UploadedFile::fake()->create('doc.pdf', 100, 'application/pdf')],
    ])->assertStatus(422);
});

it('rejeita imagem acima da dimensão máxima (anti image bomb)', function (): void {
    config(['clinical.max_photo_dimension' => 100]);

    $record = ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $this->appointment->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
    ]);

    Passport::actingAs($this->professional);

    $this->postJson("/api/v1/appointments/{$this->appointment->id}/records/{$record->id}/photos", [
        'type' => 'before',
        'photos' => [UploadedFile::fake()->image('huge.jpg', 200, 200)],
    ])->assertStatus(422);
});

// ─── Finalização e imutabilidade (CA05, CA06) ────────────────────────────────

it('finaliza o prontuário e conclui o atendimento', function (): void {
    $record = ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $this->appointment->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
    ]);

    Passport::actingAs($this->professional);

    $this->postJson("/api/v1/records/{$record->id}/finalize")
        ->assertOk()
        ->assertJsonPath('data.status', ClinicalRecord::STATUS_FINALIZED);

    expect($record->fresh()->isFinalized())->toBeTrue();
    expect($this->appointment->fresh()->status)->toBe(Appointment::STATUS_COMPLETED);
});

it('prontuário finalizado é imutável para novas fotos', function (): void {
    $record = ClinicalRecord::factory()->finalized()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $this->appointment->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
    ]);

    Passport::actingAs($this->professional);

    $this->postJson("/api/v1/appointments/{$this->appointment->id}/records/{$record->id}/photos", [
        'type' => 'before',
        'photos' => [UploadedFile::fake()->image('a.jpg')],
    ])
        ->assertStatus(409)
        ->assertJsonPath('code', 'RESOURCE_CONFLICT');
});

it('adendo só é aceito em prontuário finalizado', function (): void {
    $draft = ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $this->appointment->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
    ]);

    Passport::actingAs($this->professional);

    $this->postJson("/api/v1/records/{$draft->id}/addenda", ['notes' => 'x'])
        ->assertStatus(422);

    $draft->update(['status' => ClinicalRecord::STATUS_FINALIZED, 'finalized_at' => now()]);

    $this->postJson("/api/v1/records/{$draft->id}/addenda", ['notes' => 'Complemento pós-sessão.'])
        ->assertCreated();

    $this->assertDatabaseHas('clinical_record_addenda', [
        'clinical_record_id' => $draft->id,
        'author_id' => $this->professional->id,
    ]);
});

// ─── Linha do tempo (CA03, CA04) ─────────────────────────────────────────────

it('retorna a linha do tempo do paciente ordenada da mais recente para a mais antiga', function (): void {
    $old = ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id, 'appointment_id' => $this->appointment->id,
        'client_id' => $this->client->id, 'professional_id' => $this->professional->id,
        'created_at' => now()->subDays(3),
    ]);
    $recent = ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id, 'appointment_id' => $this->appointment->id,
        'client_id' => $this->client->id, 'professional_id' => $this->professional->id,
        'created_at' => now(),
    ]);

    Passport::actingAs($this->admin);

    $response = $this->getJson("/api/v1/clients/{$this->client->id}/timeline")
        ->assertOk()
        ->assertJsonStructure(['data' => [['id', 'date', 'procedure_name', 'notes_summary', 'photos']]]);

    expect($response->json('data.0.id'))->toBe($recent->id);
    expect($response->json('data.1.id'))->toBe($old->id);
});

it('ordena a linha do tempo pela data do atendimento (starts_at), não pela de criação', function (): void {
    $recentAppointment = makeAppointment($this->clinic, $this->professional, $this->client, $this->procedure, Appointment::STATUS_COMPLETED);
    $recentAppointment->update(['starts_at' => now()->subDay(), 'ends_at' => now()->subDay()->addHour()]);

    $oldAppointment = makeAppointment($this->clinic, $this->professional, $this->client, $this->procedure, Appointment::STATUS_COMPLETED);
    $oldAppointment->update(['starts_at' => now()->subMonth(), 'ends_at' => now()->subMonth()->addHour()]);

    // O registro do atendimento ANTIGO é criado por último (created_at mais recente):
    // a ordenação correta é por starts_at, não por created_at.
    $recentRecord = ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id, 'appointment_id' => $recentAppointment->id,
        'client_id' => $this->client->id, 'professional_id' => $this->professional->id,
        'created_at' => now()->subDays(5),
    ]);
    $oldRecord = ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id, 'appointment_id' => $oldAppointment->id,
        'client_id' => $this->client->id, 'professional_id' => $this->professional->id,
        'created_at' => now(),
    ]);

    Passport::actingAs($this->admin);

    $response = $this->getJson("/api/v1/clients/{$this->client->id}/timeline")->assertOk();

    expect($response->json('data.0.id'))->toBe($recentRecord->id);
    expect($response->json('data.1.id'))->toBe($oldRecord->id);
});

it('profissional só acessa a timeline de pacientes que atendeu', function (): void {
    $strangerClient = makeMember($this->clinic->id, 'client');

    Passport::actingAs($this->professional);

    // Cliente atendido pelo profissional → ok
    $this->getJson("/api/v1/clients/{$this->client->id}/timeline")->assertOk();

    // Cliente que o profissional nunca atendeu → 404
    $this->getJson("/api/v1/clients/{$strangerClient->id}/timeline")->assertNotFound();
});

it('profissional não acessa timeline quando o agendamento não foi efetivado (pending/cancelled)', function (): void {
    $strangerClient = makeMember($this->clinic->id, 'client');
    // Apenas um agendamento pendente entre o profissional e o cliente: não é atendimento.
    makeAppointment($this->clinic, $this->professional, $strangerClient, $this->procedure, Appointment::STATUS_PENDING);

    Passport::actingAs($this->professional);

    $this->getJson("/api/v1/clients/{$strangerClient->id}/timeline")->assertNotFound();
});

it('profissional só vê na timeline os prontuários de sua própria autoria (LGPD)', function (): void {
    // O atendimento in_progress do beforeEach garante acesso ao cliente.
    $ownRecord = ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id, 'appointment_id' => $this->appointment->id,
        'client_id' => $this->client->id, 'professional_id' => $this->professional->id,
    ]);
    // Prontuário do MESMO cliente redigido por outro profissional: não deve aparecer.
    $otherAppointment = makeAppointment($this->clinic, $this->otherProfessional, $this->client, $this->procedure, Appointment::STATUS_COMPLETED);
    ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id, 'appointment_id' => $otherAppointment->id,
        'client_id' => $this->client->id, 'professional_id' => $this->otherProfessional->id,
    ]);

    Passport::actingAs($this->professional);

    $response = $this->getJson("/api/v1/clients/{$this->client->id}/timeline")->assertOk();

    expect($response->json('data'))->toHaveCount(1);
    expect($response->json('data.0.id'))->toBe($ownRecord->id);

    // Admin enxerga o histórico completo (os dois prontuários).
    Passport::actingAs($this->admin);
    $this->getJson("/api/v1/clients/{$this->client->id}/timeline")
        ->assertOk()
        ->assertJsonCount(2, 'data');
});

// ─── Atualização de rascunho ─────────────────────────────────────────────────

it('profissional atualiza o próprio rascunho', function (): void {
    $record = ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $this->appointment->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
    ]);

    Passport::actingAs($this->professional);

    $this->putJson("/api/v1/records/{$record->id}", [
        'notes' => 'Evolução revisada após a sessão.',
        'skin_observations' => ['sensível'],
        'applied_products' => ['Ácido hialurônico'],
    ])
        ->assertOk()
        ->assertJsonPath('data.notes', 'Evolução revisada após a sessão.')
        ->assertJsonPath('data.skin_observations.0', 'sensível')
        ->assertJsonPath('data.status', ClinicalRecord::STATUS_DRAFT);

    expect($record->fresh()->notes)->toBe('Evolução revisada após a sessão.');
});

it('admin atualiza rascunho de qualquer profissional da clínica', function (): void {
    $record = ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $this->appointment->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
    ]);

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/records/{$record->id}", ['notes' => 'Ajuste pelo admin.'])
        ->assertOk();
});

it('prontuário finalizado não pode ser editado (409 RESOURCE_CONFLICT)', function (): void {
    $record = ClinicalRecord::factory()->finalized()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $this->appointment->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
    ]);

    Passport::actingAs($this->professional);

    $this->putJson("/api/v1/records/{$record->id}", ['notes' => 'Tentativa de alteração.'])
        ->assertStatus(409)
        ->assertJsonPath('code', 'RESOURCE_CONFLICT');

    expect($record->fresh()->notes)->not->toBe('Tentativa de alteração.');
});

it('profissional não atualiza rascunho de outro profissional (404)', function (): void {
    $record = ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $this->appointment->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->otherProfessional->id,
    ]);

    Passport::actingAs($this->professional);

    $this->putJson("/api/v1/records/{$record->id}", ['notes' => 'x'])
        ->assertNotFound();
});

it('recepcionista não tem permissão de atualizar prontuário (403)', function (): void {
    $record = ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $this->appointment->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
    ]);

    Passport::actingAs($this->receptionist);

    $this->putJson("/api/v1/records/{$record->id}", ['notes' => 'x'])
        ->assertForbidden();
});

it('não atualiza prontuário de outra clínica (404)', function (): void {
    $otherClinic = Clinic::factory()->create();
    $otherPro = makeMember($otherClinic->id, 'professional');
    $otherClient = makeMember($otherClinic->id, 'client');
    $otherProc = Procedure::factory()->create(['clinic_id' => $otherClinic->id]);
    $foreignAppointment = makeAppointment($otherClinic, $otherPro, $otherClient, $otherProc, Appointment::STATUS_IN_PROGRESS);

    $record = ClinicalRecord::factory()->create([
        'clinic_id' => $otherClinic->id,
        'appointment_id' => $foreignAppointment->id,
        'client_id' => $otherClient->id,
        'professional_id' => $otherPro->id,
    ]);

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/records/{$record->id}", ['notes' => 'x'])
        ->assertNotFound();
});

it('atualização exige notes válido', function (): void {
    $record = ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $this->appointment->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
    ]);

    Passport::actingAs($this->professional);

    $this->putJson("/api/v1/records/{$record->id}", ['notes' => ''])
        ->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_ERROR');
});

// ─── Contrato das respostas: relações sempre presentes ───────────────────────

it('respostas de criação, atualização e finalização incluem photos e addenda como arrays', function (): void {
    Passport::actingAs($this->professional);

    $created = $this->postJson("/api/v1/appointments/{$this->appointment->id}/records", [
        'notes' => 'Primeira evolução.',
    ])->assertCreated();

    expect($created->json('data.photos'))->toBeArray()->toBeEmpty();
    expect($created->json('data.addenda'))->toBeArray()->toBeEmpty();

    $recordId = $created->json('data.id');

    $updated = $this->putJson("/api/v1/records/{$recordId}", ['notes' => 'Evolução ajustada.'])
        ->assertOk();

    expect($updated->json('data.photos'))->toBeArray();
    expect($updated->json('data.addenda'))->toBeArray();

    $finalized = $this->postJson("/api/v1/records/{$recordId}/finalize")->assertOk();

    expect($finalized->json('data.photos'))->toBeArray();
    expect($finalized->json('data.addenda'))->toBeArray();
});

it('edição de rascunho deixa trilha de auditoria com os campos alterados', function (): void {
    $record = ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $this->appointment->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
        'notes' => 'Texto original.',
    ]);

    Passport::actingAs($this->professional);

    $this->putJson("/api/v1/records/{$record->id}", ['notes' => 'Texto revisado.'])
        ->assertOk();

    $activity = Activity::query()
        ->where('subject_type', ClinicalRecord::class)
        ->where('subject_id', $record->id)
        ->where('event', 'updated')
        ->latest('id')
        ->first();

    expect($activity)->not->toBeNull();
    expect($activity->properties['attributes']['notes'])->toBe('Texto revisado.');
    expect($activity->properties['old']['notes'])->toBe('Texto original.');
});
