<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\ClinicalRecordPhotoType;
use App\Enums\ClinicalRecordStatus;
use App\Exceptions\ResourceConflictException;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\ClinicalRecord;
use App\Models\Procedure;
use App\Models\User;
use App\Repositories\Contracts\ClinicalRecordRepositoryInterface;
use App\Repositories\Eloquent\ClinicalRecordRepository;
use App\Services\Clinical\ClinicalRecordService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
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

/**
 * Slot horário determinístico e sempre novo.
 *
 * A tabela appointments tem constraint GiST que proíbe sobreposição de horário
 * por profissional; o horário sorteado pela factory faz dois agendamentos do
 * mesmo profissional colidirem de forma intermitente.
 */
function recordSlot(): CarbonImmutable
{
    static $slot = 0;

    return CarbonImmutable::parse('2026-01-05 08:00:00')->addHours($slot++);
}

function makeAppointment(Clinic $clinic, User $professional, User $client, Procedure $procedure, AppointmentStatus $status): Appointment
{
    $startsAt = recordSlot();

    return Appointment::factory()->create([
        'clinic_id' => $clinic->id,
        'client_id' => $client->id,
        'professional_id' => $professional->id,
        'procedure_id' => $procedure->id,
        'status' => $status,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addHour(),
    ]);
}

/**
 * Prontuário do cliente do cenário em um atendimento próprio: cada atendimento
 * admite no máximo um prontuário, então cada registro exige o seu.
 */
function makeRecordInOwnAppointment(object $ctx, array $attributes = []): ClinicalRecord
{
    $appointment = makeAppointment(
        $ctx->clinic,
        $ctx->professional,
        $ctx->client,
        $ctx->procedure,
        AppointmentStatus::Completed,
    );

    return ClinicalRecord::factory()->create(array_merge([
        'clinic_id' => $ctx->clinic->id,
        'appointment_id' => $appointment->id,
        'client_id' => $ctx->client->id,
        'professional_id' => $ctx->professional->id,
    ], $attributes));
}

/**
 * @return list<ClinicalRecord>
 */
function makeRecordsInOwnAppointments(object $ctx, int $count): array
{
    return collect(range(1, $count))
        ->map(fn (): ClinicalRecord => makeRecordInOwnAppointment($ctx))
        ->all();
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

    $this->client = makeMember($this->clinic->id, 'client');
    $this->procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'duration_minutes' => 60]);

    $this->appointment = makeAppointment(
        $this->clinic,
        $this->professional,
        $this->client,
        $this->procedure,
        AppointmentStatus::InProgress,
    );
});

// ─── Criação ─────────────────────────────────────────────────────────────────

it('profissional cria prontuário quando o atendimento está in_progress', function (): void {
    Passport::actingAs($this->professional);

    $this->postJson("/api/v1/appointments/{$this->appointment->id}/records", [
        'notes' => 'Evolução: paciente sem intercorrências.',
        'skin_observations' => ['hidratada'],
        'applied_products' => ['Vitamina C'],
    ])
        ->assertCreated()
        ->assertJsonPath('data.status', ClinicalRecordStatus::Draft->value)
        ->assertJsonPath('data.applied_products.0', 'Vitamina C');

    $this->assertDatabaseHas('clinical_records', [
        'appointment_id' => $this->appointment->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
    ]);
});

it('criação do prontuário deixa trilha de auditoria com o cliente e o profissional', function (): void {
    Passport::actingAs($this->professional);

    $recordId = $this->postJson("/api/v1/appointments/{$this->appointment->id}/records", ['notes' => 'Primeira sessão.'])
        ->assertCreated()
        ->json('data.id');

    $attributes = Activity::query()
        ->where('subject_type', ClinicalRecord::class)
        ->where('subject_id', $recordId)
        ->where('event', 'created')
        ->sole()
        ->properties['attributes'];

    expect($attributes['client_id'])->toBe($this->client->id)
        ->and($attributes['professional_id'])->toBe($this->professional->id);
});

it('não cria prontuário quando o atendimento ainda está pendente', function (): void {
    $pending = makeAppointment($this->clinic, $this->professional, $this->client, $this->procedure, AppointmentStatus::Pending);

    Passport::actingAs($this->professional);

    $this->postJson("/api/v1/appointments/{$pending->id}/records", ['notes' => 'x'])
        ->assertStatus(422);
});

it('profissional não cria prontuário de atendimento que não conduziu', function (): void {
    $foreign = makeAppointment($this->clinic, $this->otherProfessional, $this->client, $this->procedure, AppointmentStatus::InProgress);

    Passport::actingAs($this->professional);

    $this->postJson("/api/v1/appointments/{$foreign->id}/records", ['notes' => 'x'])
        ->assertNotFound();
});

it('admin cria prontuário de qualquer atendimento da clínica', function (): void {
    $foreign = makeAppointment($this->clinic, $this->otherProfessional, $this->client, $this->procedure, AppointmentStatus::Completed);

    Passport::actingAs($this->admin);

    $this->postJson("/api/v1/appointments/{$foreign->id}/records", ['notes' => 'Registro pelo admin.'])
        ->assertCreated();
});

it('não acessa atendimento de outra clínica (404)', function (): void {
    $otherClinic = Clinic::factory()->create();
    $otherPro = makeMember($otherClinic->id, 'professional');
    $otherClient = makeMember($otherClinic->id, 'client');
    $otherProc = Procedure::factory()->create(['clinic_id' => $otherClinic->id]);
    $foreign = makeAppointment($otherClinic, $otherPro, $otherClient, $otherProc, AppointmentStatus::InProgress);

    Passport::actingAs($this->admin);

    $this->postJson("/api/v1/appointments/{$foreign->id}/records", ['notes' => 'x'])
        ->assertNotFound();
});

describe('rascunho sem evolução', function (): void {
    it('abre o rascunho sem evolução e aceita a foto de antes nele', function (array $payload): void {
        Passport::actingAs($this->professional);

        $created = $this->postJson("/api/v1/appointments/{$this->appointment->id}/records", $payload)
            ->assertCreated()
            ->assertJsonPath('data.notes', null)
            ->assertJsonPath('data.status', ClinicalRecordStatus::Draft->value)
            ->assertJsonPath('data.photos', []);

        $recordId = $created->json('data.id');

        expect(ClinicalRecord::findOrFail($recordId)->notes)->toBeNull();

        $this->postJson("/api/v1/appointments/{$this->appointment->id}/records/{$recordId}/photos", [
            'type' => 'before',
            'photos' => [UploadedFile::fake()->image('antes.jpg')],
        ])
            ->assertCreated()
            ->assertJsonCount(1, 'data.photos')
            ->assertJsonPath('data.photos.0.type', ClinicalRecordPhotoType::Before->value);
    })->with([
        'sem o campo' => [[]],
        'evolução vazia' => [['notes' => '']],
        'evolução só com espaços' => [['notes' => '   ']],
        'evolução nula' => [['notes' => null]],
    ]);

    it('apaga a evolução do rascunho quando a edição a manda vazia', function (): void {
        $record = ClinicalRecord::factory()->create([
            'clinic_id' => $this->clinic->id,
            'appointment_id' => $this->appointment->id,
            'client_id' => $this->client->id,
            'professional_id' => $this->professional->id,
            'notes' => 'Evolução que será apagada.',
        ]);

        Passport::actingAs($this->professional);

        $this->putJson("/api/v1/records/{$record->id}", ['notes' => ''])
            ->assertOk()
            ->assertJsonPath('data.notes', null)
            ->assertJsonPath('data.status', ClinicalRecordStatus::Draft->value);

        expect($record->fresh()->notes)->toBeNull();
    });

    it('recusa evolução acima de 10.000 caracteres na criação e na edição', function (string $method): void {
        $record = $method === 'put'
            ? ClinicalRecord::factory()->create([
                'clinic_id' => $this->clinic->id,
                'appointment_id' => $this->appointment->id,
                'client_id' => $this->client->id,
                'professional_id' => $this->professional->id,
            ])
            : null;

        $url = $record === null
            ? "/api/v1/appointments/{$this->appointment->id}/records"
            : "/api/v1/records/{$record->id}";

        Passport::actingAs($this->professional);

        $this->json(strtoupper($method), $url, ['notes' => str_repeat('a', 10001)])
            ->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonValidationErrors(['notes'], 'details');

        $this->json(strtoupper($method), $url, ['notes' => str_repeat('a', 10000)])
            ->assertSuccessful();
    })->with(['criação' => 'post', 'edição' => 'put']);
});

// ─── Um prontuário por atendimento ───────────────────────────────────────────

it('recusa o segundo prontuário do atendimento com 409 RESOURCE_CONFLICT sem gravar nada', function (): void {
    ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $this->appointment->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
        'notes' => 'Evolução original.',
    ]);

    Passport::actingAs($this->professional);

    $this->postJson("/api/v1/appointments/{$this->appointment->id}/records", ['notes' => 'Tentativa de duplicar.'])
        ->assertStatus(409)
        ->assertJsonPath('code', 'RESOURCE_CONFLICT');

    expect(ClinicalRecord::where('appointment_id', $this->appointment->id)->count())->toBe(1);
    expect(ClinicalRecord::where('appointment_id', $this->appointment->id)->value('notes'))
        ->toBe('Evolução original.');
});

it('orienta a editar o registro existente quando o prontuário do atendimento está em rascunho', function (): void {
    ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $this->appointment->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
        'status' => ClinicalRecordStatus::Draft,
    ]);

    Passport::actingAs($this->professional);

    $message = $this->postJson("/api/v1/appointments/{$this->appointment->id}/records", ['notes' => 'Outra evolução.'])
        ->assertStatus(409)
        ->json('message');

    expect(Str::lower((string) $message))->toContain('edite');
    expect(Str::lower((string) $message))->not->toContain('adendo');
});

it('orienta a adicionar adendo quando o prontuário do atendimento já foi finalizado', function (): void {
    ClinicalRecord::factory()->finalized()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $this->appointment->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
    ]);

    Passport::actingAs($this->professional);

    $message = $this->postJson("/api/v1/appointments/{$this->appointment->id}/records", ['notes' => 'Outra evolução.'])
        ->assertStatus(409)
        ->json('message');

    expect(Str::lower((string) $message))->toContain('adendo');
});

it('prontuário excluído não impede um novo prontuário no mesmo atendimento', function (): void {
    $removed = ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $this->appointment->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
    ]);
    $removed->delete();

    Passport::actingAs($this->professional);

    $created = $this->postJson("/api/v1/appointments/{$this->appointment->id}/records", ['notes' => 'Evolução refeita.'])
        ->assertCreated()
        ->json('data.id');

    expect($created)->not->toBe($removed->id);
    expect(ClinicalRecord::where('appointment_id', $this->appointment->id)->count())->toBe(1);
});

it('apresenta o mesmo conflito quando a duplicidade só é detectada pelo banco', function (): void {
    $existing = ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $this->appointment->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
    ]);

    // Mensagem de referência: a duplicidade percebida antes do insert.
    $expectedMessage = null;

    try {
        app(ClinicalRecordService::class)->createForAppointment(
            $this->professional,
            $this->appointment,
            ['notes' => 'Duplicata percebida antes do insert.'],
        );
    } catch (ResourceConflictException $e) {
        $expectedMessage = $e->getMessage();
    }

    expect($expectedMessage)->toBeString();

    // Simula a corrida: na primeira consulta o registro concorrente ainda não
    // está visível e a duplicidade só aparece quando o banco recusa o insert.
    $repository = Mockery::mock(ClinicalRecordRepository::class)->makePartial();
    $repository->shouldReceive('findByAppointment')->twice()->andReturn(null, $existing);
    app()->instance(ClinicalRecordRepositoryInterface::class, $repository);

    Passport::actingAs($this->professional);

    $this->postJson("/api/v1/appointments/{$this->appointment->id}/records", ['notes' => 'Duplicata detectada pelo banco.'])
        ->assertStatus(409)
        ->assertJsonPath('code', 'RESOURCE_CONFLICT')
        ->assertJsonPath('message', $expectedMessage);
});

// ─── Fotos ───────────────────────────────────────────────────────────────────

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
        expect($photo->type)->toBe(ClinicalRecordPhotoType::Before);
    }
});

it('grava foto e miniatura na pasta da clínica e do paciente do prontuário, com nome do servidor e extensão do conteúdo', function (): void {
    $record = ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $this->appointment->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
    ]);
    $outraClinica = Clinic::factory()->create();
    $pacienteAlheio = User::factory()->create(['clinic_id' => $outraClinica->id]);
    $png = UploadedFile::fake()->image('original.png', 400, 300)->getContent();
    $arquivo = UploadedFile::fake()->createWithContent('../../malicioso.jpg', $png)->mimeType('image/png');

    Passport::actingAs($this->professional);

    $this->postJson("/api/v1/appointments/{$this->appointment->id}/records/{$record->id}/photos", [
        'type' => 'before',
        'clinic_id' => $outraClinica->id,
        'client_id' => $pacienteAlheio->id,
        'photos' => [$arquivo],
    ])->assertCreated();

    $photo = $record->photos()->sole();
    $pasta = preg_quote("clinics/{$this->clinic->id}/clients/{$this->client->id}/photos/{$record->id}/", '#');
    $uuid = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    expect($photo->path)->toMatch("#^{$pasta}{$uuid}\.png$#")
        ->and($photo->thumbnail_path)->toMatch("#^{$pasta}thumb_{$uuid}\.(jpg|png)$#");

    Storage::disk('clinical')->assertExists([$photo->path, $photo->thumbnail_path]);
});

it('rejeita upload acima de 10 fotos dizendo o máximo por vez', function (): void {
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
    ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['photos' => 'Envie no máximo 10 fotos por vez.'], 'details');
});

it('rejeita lote sem foto pedindo ao menos uma', function (): void {
    $record = ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $this->appointment->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
    ]);

    Passport::actingAs($this->professional);

    $this->postJson("/api/v1/appointments/{$this->appointment->id}/records/{$record->id}/photos", [
        'type' => 'after',
        'photos' => [],
    ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['photos' => 'Escolha ao menos uma foto.'], 'details');
});

it('rejeita foto cujo upload falhou no servidor pedindo nova tentativa', function (): void {
    $record = ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $this->appointment->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
    ]);
    $failedUpload = new UploadedFile(
        UploadedFile::fake()->image('a.jpg')->getPathname(),
        'a.jpg',
        'image/jpeg',
        UPLOAD_ERR_INI_SIZE,
        true,
    );

    Passport::actingAs($this->professional);

    $this->postJson("/api/v1/appointments/{$this->appointment->id}/records/{$record->id}/photos", [
        'type' => 'before',
        'photos' => [$failedUpload],
    ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['photos.0' => 'Não foi possível receber a foto. Tente de novo.'], 'details');
});

it('rejeita upload com tipo de foto fora de before/after mantendo a mensagem de valor inválido', function (): void {
    $record = ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $this->appointment->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
    ]);

    Passport::actingAs($this->professional);

    $this->postJson("/api/v1/appointments/{$this->appointment->id}/records/{$record->id}/photos", [
        'type' => 'during',
        'photos' => [UploadedFile::fake()->image('a.jpg')],
    ])
        ->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('details.type.0', 'O valor do campo type é inválido.');

    expect($record->photos()->count())->toBe(0);
});

it('rejeita upload de arquivo que não é imagem dizendo que precisa ser JPEG ou PNG', function (): void {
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
    ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['photos.0' => 'A foto precisa ser JPEG ou PNG.'], 'details');
});

it('aceita foto de 5 MB e rejeita a que passa disso', function (int $kilobytes, int $status): void {
    $record = ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $this->appointment->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
    ]);

    Passport::actingAs($this->professional);

    $response = $this->postJson("/api/v1/appointments/{$this->appointment->id}/records/{$record->id}/photos", [
        'type' => 'before',
        'photos' => [UploadedFile::fake()->image('foto.jpg', 100, 100)->size($kilobytes)],
    ])->assertStatus($status);

    if ($status === 422) {
        $response->assertJsonValidationErrors(['photos.0' => 'A foto passa de 5 MB.'], 'details');
    }
})->with([
    'no limite' => [5120, 201],
    'acima do limite' => [5121, 422],
]);

it('rejeita imagem acima da dimensão máxima (anti image bomb) dizendo o limite efetivo', function (int $configured, int $width, string $message): void {
    config(['clinical.max_photo_dimension' => $configured]);

    $record = ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $this->appointment->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
    ]);

    Passport::actingAs($this->professional);

    $this->postJson("/api/v1/appointments/{$this->appointment->id}/records/{$record->id}/photos", [
        'type' => 'before',
        'photos' => [UploadedFile::fake()->image('huge.jpg', $width, 1)],
    ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['photos.0' => $message], 'details');
})->with([
    'limite do config' => [100, 200, 'A foto passa de 100 px de lado.'],
    'config acima do teto rígido' => [9000, 8001, 'A foto passa de 8000 px de lado.'],
]);

// ─── Finalização e imutabilidade ─────────────────────────────────────────────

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
        ->assertJsonPath('data.status', ClinicalRecordStatus::Finalized->value);

    expect($record->fresh()->isFinalized())->toBeTrue();
    expect($this->appointment->fresh()->status)->toBe(AppointmentStatus::Completed);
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

    $draft->update(['status' => ClinicalRecordStatus::Finalized, 'finalized_at' => now()]);

    $this->postJson("/api/v1/records/{$draft->id}/addenda", ['notes' => 'Complemento pós-sessão.'])
        ->assertCreated();

    $this->assertDatabaseHas('clinical_record_addenda', [
        'clinical_record_id' => $draft->id,
        'author_id' => $this->professional->id,
    ]);
});

// ─── Linha do tempo ──────────────────────────────────────────────────────────

it('ordena a linha do tempo pela data do atendimento (starts_at), não pela de criação', function (): void {
    $recentAppointment = makeAppointment($this->clinic, $this->professional, $this->client, $this->procedure, AppointmentStatus::Completed);
    $recentAppointment->update(['starts_at' => now()->subDay(), 'ends_at' => now()->subDay()->addHour()]);

    $oldAppointment = makeAppointment($this->clinic, $this->professional, $this->client, $this->procedure, AppointmentStatus::Completed);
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
    makeAppointment($this->clinic, $this->professional, $strangerClient, $this->procedure, AppointmentStatus::Pending);

    Passport::actingAs($this->professional);

    $this->getJson("/api/v1/clients/{$strangerClient->id}/timeline")->assertNotFound();
});

it('profissional que atendeu o cliente vê na timeline também o prontuário redigido por colega, identificado pelo autor', function (): void {
    // O atendimento in_progress do beforeEach garante acesso ao cliente.
    $ownRecord = ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id, 'appointment_id' => $this->appointment->id,
        'client_id' => $this->client->id, 'professional_id' => $this->professional->id,
    ]);
    // Prontuário do MESMO cliente redigido por outro profissional: também deve aparecer.
    $otherAppointment = makeAppointment($this->clinic, $this->otherProfessional, $this->client, $this->procedure, AppointmentStatus::Completed);
    $colleagueRecord = ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id, 'appointment_id' => $otherAppointment->id,
        'client_id' => $this->client->id, 'professional_id' => $this->otherProfessional->id,
    ]);

    Passport::actingAs($this->professional);

    $response = $this->getJson("/api/v1/clients/{$this->client->id}/timeline")->assertOk();

    expect($response->json('data'))->toHaveCount(2);
    expect(collect($response->json('data'))->pluck('id')->all())
        ->toContain($ownRecord->id)
        ->toContain($colleagueRecord->id);
    expect(collect($response->json('data'))->firstWhere('id', $colleagueRecord->id)['professional_name'])
        ->toBe($this->otherProfessional->name);
});

it('admin acessa a timeline de cliente que nenhum profissional atendeu ainda', function (): void {
    $strangerClient = makeMember($this->clinic->id, 'client');

    Passport::actingAs($this->admin);

    $this->getJson("/api/v1/clients/{$strangerClient->id}/timeline")
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

it('não acessa a timeline de cliente de outra clínica (404)', function (): void {
    $otherClinic = Clinic::factory()->create();
    $otherClient = makeMember($otherClinic->id, 'client');

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    Passport::actingAs($this->admin);

    $this->getJson("/api/v1/clients/{$otherClient->id}/timeline")
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');
});

it('timeline não expõe prontuário de outra clínica vinculado ao mesmo cliente', function (): void {
    $otherClinic = Clinic::factory()->create();
    $otherPro = makeMember($otherClinic->id, 'professional');
    $otherProc = Procedure::factory()->create(['clinic_id' => $otherClinic->id]);
    $foreignAppointment = makeAppointment($otherClinic, $otherPro, $this->client, $otherProc, AppointmentStatus::Completed);

    // Registro gravado sob outra clínica: jamais deve vazar para a timeline daqui.
    ClinicalRecord::factory()->create([
        'clinic_id' => $otherClinic->id, 'appointment_id' => $foreignAppointment->id,
        'client_id' => $this->client->id, 'professional_id' => $otherPro->id,
    ]);

    $ownRecord = ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id, 'appointment_id' => $this->appointment->id,
        'client_id' => $this->client->id, 'professional_id' => $this->professional->id,
    ]);

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    Passport::actingAs($this->admin);

    $response = $this->getJson("/api/v1/clients/{$this->client->id}/timeline")->assertOk();

    expect($response->json('data'))->toHaveCount(1);
    expect($response->json('data.0.id'))->toBe($ownRecord->id);
});

it('timeline pagina com 15 itens por padrão', function (): void {
    makeRecordsInOwnAppointments($this, 16);

    Passport::actingAs($this->admin);

    $this->getJson("/api/v1/clients/{$this->client->id}/timeline")
        ->assertOk()
        ->assertJsonCount(15, 'data')
        ->assertJsonPath('meta.per_page', 15)
        ->assertJsonPath('meta.total', 16);
});

it('timeline respeita o per_page informado', function (): void {
    makeRecordsInOwnAppointments($this, 8);

    Passport::actingAs($this->admin);

    $this->getJson("/api/v1/clients/{$this->client->id}/timeline?per_page=5")
        ->assertOk()
        ->assertJsonCount(5, 'data')
        ->assertJsonPath('meta.per_page', 5);
});

it('timeline limita o per_page ao teto de 20', function (): void {
    makeRecordsInOwnAppointments($this, 22);

    Passport::actingAs($this->admin);

    $this->getJson("/api/v1/clients/{$this->client->id}/timeline?per_page=100")
        ->assertOk()
        ->assertJsonCount(20, 'data')
        ->assertJsonPath('meta.per_page', 20);
});

it('desempata registros de atendimentos no mesmo horário pelo created_at mais recente', function (): void {
    // Mesmo horário para profissionais diferentes: starts_at empata e a ordem
    // só é determinística pelo critério de desempate.
    $startsAt = now()->subDay()->startOfHour();

    $firstAppointment = makeAppointment($this->clinic, $this->professional, $this->client, $this->procedure, AppointmentStatus::Completed);
    $firstAppointment->update(['starts_at' => $startsAt, 'ends_at' => $startsAt->copy()->addHour()]);

    $secondAppointment = makeAppointment($this->clinic, $this->otherProfessional, $this->client, $this->procedure, AppointmentStatus::Completed);
    $secondAppointment->update(['starts_at' => $startsAt, 'ends_at' => $startsAt->copy()->addHour()]);

    $first = ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id, 'appointment_id' => $firstAppointment->id,
        'client_id' => $this->client->id, 'professional_id' => $this->professional->id,
        'created_at' => now()->subHours(3),
    ]);
    $second = ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id, 'appointment_id' => $secondAppointment->id,
        'client_id' => $this->client->id, 'professional_id' => $this->otherProfessional->id,
        'created_at' => now(),
    ]);

    Passport::actingAs($this->admin);

    $response = $this->getJson("/api/v1/clients/{$this->client->id}/timeline")->assertOk();

    expect($response->json('data.0.id'))->toBe($second->id);
    expect($response->json('data.1.id'))->toBe($first->id);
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
        ->assertJsonPath('data.status', ClinicalRecordStatus::Draft->value);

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

it('profissional que atendeu o cliente lê mas não escreve no prontuário do colega (404)', function (): void {
    // Contraponto do afrouxamento da leitura: a escrita segue restrita ao autor.
    $otherAppointment = makeAppointment($this->clinic, $this->otherProfessional, $this->client, $this->procedure, AppointmentStatus::Completed);
    $colleagueRecord = ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $otherAppointment->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->otherProfessional->id,
        'notes' => 'Evolução do colega.',
    ]);

    Passport::actingAs($this->professional);

    $this->getJson("/api/v1/clients/{$this->client->id}/timeline")
        ->assertOk()
        ->assertJsonPath('data.0.id', $colleagueRecord->id);

    $this->putJson("/api/v1/records/{$colleagueRecord->id}", ['notes' => 'Alteração indevida.'])
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');

    expect($colleagueRecord->fresh()->notes)->toBe('Evolução do colega.');
});

it('não atualiza prontuário de outra clínica (404)', function (): void {
    $otherClinic = Clinic::factory()->create();
    $otherPro = makeMember($otherClinic->id, 'professional');
    $otherClient = makeMember($otherClinic->id, 'client');
    $otherProc = Procedure::factory()->create(['clinic_id' => $otherClinic->id]);
    $foreignAppointment = makeAppointment($otherClinic, $otherPro, $otherClient, $otherProc, AppointmentStatus::InProgress);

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
