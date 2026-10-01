<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\ClinicalRecordPhotoType;
use App\Enums\ClinicalRecordStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\ClinicalRecord;
use App\Models\ClinicalRecordAddendum;
use App\Models\ClinicalRecordPhoto;
use App\Models\Procedure;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

function makeTimelineMember(string $clinicId, string $role): User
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
function timelineSlot(): CarbonImmutable
{
    static $slot = 0;

    return CarbonImmutable::parse('2026-01-05 08:00:00')->addHours($slot++);
}

function makeTimelineAppointment(Clinic $clinic, User $professional, User $client, Procedure $procedure, AppointmentStatus $status): Appointment
{
    $startsAt = timelineSlot();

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
 * Prontuário finalizado do cliente do cenário, redigido pelo profissional informado.
 */
function makeTimelineRecord(object $ctx, User $professional, ClinicalRecordStatus $status = ClinicalRecordStatus::Finalized): ClinicalRecord
{
    $appointment = makeTimelineAppointment(
        $ctx->clinic,
        $professional,
        $ctx->client,
        $ctx->procedure,
        AppointmentStatus::Completed,
    );

    return ClinicalRecord::factory()->create([
        'clinic_id' => $ctx->clinic->id,
        'appointment_id' => $appointment->id,
        'client_id' => $ctx->client->id,
        'professional_id' => $professional->id,
        'status' => $status,
    ]);
}

function makeTimelinePhoto(ClinicalRecord $record, ClinicalRecordPhotoType $type, CarbonInterface $createdAt): ClinicalRecordPhoto
{
    return ClinicalRecordPhoto::factory()->create([
        'clinic_id' => $record->clinic_id,
        'clinical_record_id' => $record->id,
        'type' => $type,
        'disk' => 'clinical',
        'created_at' => $createdAt,
    ]);
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->admin = makeTimelineMember($this->clinic->id, 'admin');
    $this->professional = makeTimelineMember($this->clinic->id, 'professional');
    $this->otherProfessional = makeTimelineMember($this->clinic->id, 'professional');
    $this->client = makeTimelineMember($this->clinic->id, 'client');
    $this->procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'duration_minutes' => 60]);

    // Garante o vínculo de atendimento do profissional principal com o cliente.
    $this->appointment = makeTimelineAppointment(
        $this->clinic,
        $this->professional,
        $this->client,
        $this->procedure,
        AppointmentStatus::InProgress,
    );
});

function longClinicalNotes(): string
{
    return str_repeat('evolução_clínica_detalhada|', 10);
}

// ─── Campos completos do prontuário na linha do tempo ────────────────────────

it('entrega o texto integral das anotações do prontuário, sem truncar', function (): void {
    $notes = longClinicalNotes();

    $record = makeTimelineRecord($this, $this->professional);
    $record->forceFill(['notes' => $notes])->save();

    Passport::actingAs($this->admin);

    $response = $this->getJson("/api/v1/clients/{$this->client->id}/timeline")->assertOk();

    // Pré-condição do cenário: sem isto o teste passaria por texto curto demais.
    expect(mb_strlen($notes))->toBeGreaterThan(200);
    expect($response->json('data.0.notes'))->toBe($notes);
});

it('mantém o resumo das anotações cortado em 200 caracteres no mesmo prontuário de texto longo', function (): void {
    $notes = longClinicalNotes();

    $record = makeTimelineRecord($this, $this->professional);
    $record->forceFill(['notes' => $notes])->save();

    Passport::actingAs($this->admin);

    $entry = $this->getJson("/api/v1/clients/{$this->client->id}/timeline")->assertOk()->json('data.0');

    expect($entry)->toHaveKey('notes_summary');
    expect($entry['notes_summary'])->not->toBe($notes);
    expect($entry['notes_summary'])->toEndWith('...');
    expect(mb_substr($entry['notes_summary'], 0, -3))->toBe(mb_substr($notes, 0, 200));
});

it('não corta o resumo quando as anotações têm exatamente 200 caracteres', function (): void {
    $notes = str_repeat('a', 200);

    $record = makeTimelineRecord($this, $this->professional);
    $record->forceFill(['notes' => $notes])->save();

    Passport::actingAs($this->admin);

    $entry = $this->getJson("/api/v1/clients/{$this->client->id}/timeline")->assertOk()->json('data.0');

    expect($entry['notes_summary'])->toBe($notes);
    expect($entry['notes'])->toBe($notes);
});

it('preserva acentuação e quebras de linha das anotações na timeline', function (): void {
    $notes = "Avaliação inicial:\n- pele oleosa na zona T;\n- hiperpigmentação pós-inflamatória.\nOrientação: fotoproteção diária.";

    $record = makeTimelineRecord($this, $this->professional);
    $record->forceFill(['notes' => $notes])->save();

    Passport::actingAs($this->admin);

    expect($this->getJson("/api/v1/clients/{$this->client->id}/timeline")->assertOk()->json('data.0.notes'))
        ->toBe($notes);
});

it('devolve as observações de pele e os produtos aplicados com os valores gravados', function (): void {
    $record = makeTimelineRecord($this, $this->professional);
    $record->forceFill([
        'skin_observations' => ['eritema leve', 'sem descamação'],
        'applied_products' => ['Ácido mandélico 30%', 'Protetor solar FPS 50'],
    ])->save();

    Passport::actingAs($this->admin);

    $entry = $this->getJson("/api/v1/clients/{$this->client->id}/timeline")->assertOk()->json('data.0');

    expect($entry['skin_observations'])->toBe(['eritema leve', 'sem descamação']);
    expect($entry['applied_products'])->toBe(['Ácido mandélico 30%', 'Protetor solar FPS 50']);
});

it('devolve arrays vazios quando as observações de pele e os produtos aplicados estão nulos', function (): void {
    $record = makeTimelineRecord($this, $this->professional);
    $record->forceFill(['skin_observations' => null, 'applied_products' => null])->save();

    Passport::actingAs($this->admin);

    $entry = $this->getJson("/api/v1/clients/{$this->client->id}/timeline")->assertOk()->json('data.0');

    // Chave ausente, null e [] são três respostas distintas: o contrato exige [].
    expect($entry)->toHaveKey('skin_observations');
    expect($entry)->toHaveKey('applied_products');
    expect($entry['skin_observations'])->toBeArray()->toBeEmpty();
    expect($entry['applied_products'])->toBeArray()->toBeEmpty();
});

it('mantém como vazios os arrays gravados vazios', function (): void {
    $record = makeTimelineRecord($this, $this->professional);
    $record->forceFill(['skin_observations' => [], 'applied_products' => []])->save();

    Passport::actingAs($this->admin);

    $entry = $this->getJson("/api/v1/clients/{$this->client->id}/timeline")->assertOk()->json('data.0');

    expect($entry['skin_observations'])->toBeArray()->toBeEmpty();
    expect($entry['applied_products'])->toBeArray()->toBeEmpty();
});

it('entrega ao profissional que atendeu o cliente os mesmos campos completos vistos pelo admin', function (): void {
    $notes = longClinicalNotes();

    $record = makeTimelineRecord($this, $this->professional);
    $record->forceFill([
        'notes' => $notes,
        'skin_observations' => ['pele hidratada'],
        'applied_products' => ['Vitamina C 10%'],
    ])->save();

    Passport::actingAs($this->professional);

    $entry = $this->getJson("/api/v1/clients/{$this->client->id}/timeline")->assertOk()->json('data.0');

    expect($entry['notes'])->toBe($notes);
    expect($entry['skin_observations'])->toBe(['pele hidratada']);
    expect($entry['applied_products'])->toBe(['Vitamina C 10%']);
});

// ─── Adendos na linha do tempo ───────────────────────────────────────────────

it('traz cada adendo da entrada da timeline com o contrato completo de campos', function (): void {
    $this->freezeTime();

    $record = makeTimelineRecord($this, $this->professional);
    $addendum = ClinicalRecordAddendum::factory()->create([
        'clinic_id' => $this->clinic->id,
        'clinical_record_id' => $record->id,
        'author_id' => $this->professional->id,
        'notes' => 'Paciente relatou leve ardência 24h após a sessão.',
    ]);

    Passport::actingAs($this->admin);

    $response = $this->getJson("/api/v1/clients/{$this->client->id}/timeline")
        ->assertOk()
        ->assertJsonStructure([
            'data' => [
                ['addenda' => [['id', 'clinical_record_id', 'author_id', 'author_name', 'notes', 'created_at']]],
            ],
        ]);

    expect($response->json('data.0.addenda'))->toHaveCount(1);
    expect($response->json('data.0.addenda.0.id'))->toBe($addendum->id);
    expect($response->json('data.0.addenda.0.clinical_record_id'))->toBe($record->id);
    expect($response->json('data.0.addenda.0.author_id'))->toBe($this->professional->id);
    expect($response->json('data.0.addenda.0.author_name'))->toBe($this->professional->name);
    expect($response->json('data.0.addenda.0.notes'))->toBe('Paciente relatou leve ardência 24h após a sessão.');
    expect($response->json('data.0.addenda.0.created_at'))->toBe($addendum->created_at->toISOString());
});

it('entrega addenda como array vazio quando o prontuário não tem adendos', function (): void {
    makeTimelineRecord($this, $this->professional);

    Passport::actingAs($this->admin);

    $response = $this->getJson("/api/v1/clients/{$this->client->id}/timeline")->assertOk();

    expect($response->json('data.0'))->toHaveKey('addenda');
    expect($response->json('data.0.addenda'))->toBeArray()->toBeEmpty();
});

it('ordena os adendos do mais antigo para o mais recente, independentemente da ordem de inserção', function (): void {
    $this->freezeTime();

    $record = makeTimelineRecord($this, $this->professional);

    // Inserção fora de ordem cronológica de propósito.
    $middle = ClinicalRecordAddendum::factory()->create([
        'clinic_id' => $this->clinic->id,
        'clinical_record_id' => $record->id,
        'author_id' => $this->professional->id,
        'notes' => 'Segundo adendo.',
        'created_at' => now()->subHours(5),
    ]);
    $newest = ClinicalRecordAddendum::factory()->create([
        'clinic_id' => $this->clinic->id,
        'clinical_record_id' => $record->id,
        'author_id' => $this->professional->id,
        'notes' => 'Terceiro adendo.',
        'created_at' => now(),
    ]);
    $oldest = ClinicalRecordAddendum::factory()->create([
        'clinic_id' => $this->clinic->id,
        'clinical_record_id' => $record->id,
        'author_id' => $this->professional->id,
        'notes' => 'Primeiro adendo.',
        'created_at' => now()->subDay(),
    ]);

    Passport::actingAs($this->admin);

    $response = $this->getJson("/api/v1/clients/{$this->client->id}/timeline")->assertOk();

    expect(collect($response->json('data.0.addenda'))->pluck('id')->all())
        ->toBe([$oldest->id, $middle->id, $newest->id]);
});

it('profissional que atendeu o cliente vê na timeline o adendo escrito por colega', function (): void {
    $record = makeTimelineRecord($this, $this->otherProfessional);
    $addendum = ClinicalRecordAddendum::factory()->create([
        'clinic_id' => $this->clinic->id,
        'clinical_record_id' => $record->id,
        'author_id' => $this->otherProfessional->id,
        'notes' => 'Complemento do colega.',
    ]);

    Passport::actingAs($this->professional);

    $response = $this->getJson("/api/v1/clients/{$this->client->id}/timeline")->assertOk();

    $entry = collect($response->json('data'))->firstWhere('id', $record->id);

    expect($entry)->not->toBeNull();
    expect(collect($entry['addenda'])->pluck('id')->all())->toBe([$addendum->id]);
    expect($entry['addenda'][0]['notes'])->toBe('Complemento do colega.');
});

it('author_name do adendo identifica quem o escreveu, mesmo sendo diferente do autor do prontuário', function (): void {
    $record = makeTimelineRecord($this, $this->professional);
    ClinicalRecordAddendum::factory()->create([
        'clinic_id' => $this->clinic->id,
        'clinical_record_id' => $record->id,
        'author_id' => $this->otherProfessional->id,
        'notes' => 'Adendo redigido por outro profissional.',
    ]);

    Passport::actingAs($this->admin);

    $this->getJson("/api/v1/clients/{$this->client->id}/timeline")
        ->assertOk()
        ->assertJsonPath('data.0.professional_name', $this->professional->name)
        ->assertJsonPath('data.0.addenda.0.author_id', $this->otherProfessional->id)
        ->assertJsonPath('data.0.addenda.0.author_name', $this->otherProfessional->name);
});

it('não expõe na timeline adendo gravado sob outra clínica', function (): void {
    $otherClinic = Clinic::factory()->create();
    $record = makeTimelineRecord($this, $this->professional);

    $foreign = ClinicalRecordAddendum::factory()->create([
        'clinic_id' => $otherClinic->id,
        'clinical_record_id' => $record->id,
        'author_id' => makeTimelineMember($otherClinic->id, 'professional')->id,
        'notes' => 'Adendo de outra clínica.',
    ]);
    $own = ClinicalRecordAddendum::factory()->create([
        'clinic_id' => $this->clinic->id,
        'clinical_record_id' => $record->id,
        'author_id' => $this->professional->id,
        'notes' => 'Adendo desta clínica.',
    ]);

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    Passport::actingAs($this->admin);

    $response = $this->getJson("/api/v1/clients/{$this->client->id}/timeline")->assertOk();

    $ids = collect($response->json('data.0.addenda'))->pluck('id')->all();

    expect($ids)->toBe([$own->id]);
    expect($ids)->not->toContain($foreign->id);
});

it('documenta o comportamento com autor removido: author_name nulo e author_id preservado', function (): void {
    $record = makeTimelineRecord($this, $this->professional);
    ClinicalRecordAddendum::factory()->create([
        'clinic_id' => $this->clinic->id,
        'clinical_record_id' => $record->id,
        'author_id' => $this->otherProfessional->id,
        'notes' => 'Adendo de profissional desligado.',
    ]);

    $this->otherProfessional->delete();

    Passport::actingAs($this->admin);

    $this->getJson("/api/v1/clients/{$this->client->id}/timeline")
        ->assertOk()
        ->assertJsonPath('data.0.addenda.0.author_id', $this->otherProfessional->id)
        ->assertJsonPath('data.0.addenda.0.author_name', null);
});

// ─── Regressão: author_name não vaza onde a relação não é carregada ──────────

it('resposta de criação de adendo (201) não expõe author_name', function (): void {
    $record = makeTimelineRecord($this, $this->professional);

    Passport::actingAs($this->professional);

    $response = $this->postJson("/api/v1/records/{$record->id}/addenda", [
        'notes' => 'Complemento pós-sessão.',
    ])->assertCreated();

    expect($response->json('data'))->toHaveKeys(['id', 'clinical_record_id', 'author_id', 'notes', 'created_at']);
    expect($response->json('data'))->not->toHaveKey('author_name');
});

it('respostas de prontuário (POST/PUT) não expõem author_name nos adendos', function (): void {
    $appointment = makeTimelineAppointment(
        $this->clinic,
        $this->professional,
        $this->client,
        $this->procedure,
        AppointmentStatus::InProgress,
    );

    Passport::actingAs($this->professional);

    $created = $this->postJson("/api/v1/appointments/{$appointment->id}/records", [
        'notes' => 'Primeira evolução.',
    ])->assertCreated();

    expect($created->json('data.addenda'))->toBeArray()->toBeEmpty();

    $recordId = $created->json('data.id');

    ClinicalRecordAddendum::factory()->create([
        'clinic_id' => $this->clinic->id,
        'clinical_record_id' => $recordId,
        'author_id' => $this->professional->id,
        'notes' => 'Adendo.',
    ]);

    $updated = $this->putJson("/api/v1/records/{$recordId}", ['notes' => 'Evolução ajustada.'])
        ->assertOk();

    expect($updated->json('data.addenda'))->toHaveCount(1);
    expect($updated->json('data.addenda.0'))->not->toHaveKey('author_name');
});

// ─── Fotos na linha do tempo ─────────────────────────────────────────────────

it('ordena as fotos do prontuário da mais antiga para a mais recente', function (): void {
    Storage::fake('clinical');
    config(['clinical.disk' => 'clinical']);

    $record = makeTimelineRecord($this, $this->professional);

    // Inserção fora de ordem cronológica de propósito.
    $middle = makeTimelinePhoto($record, ClinicalRecordPhotoType::After, now()->subHours(5));
    $newest = makeTimelinePhoto($record, ClinicalRecordPhotoType::After, now());
    $oldest = makeTimelinePhoto($record, ClinicalRecordPhotoType::Before, now()->subDay());

    Passport::actingAs($this->admin);

    $response = $this->getJson("/api/v1/clients/{$this->client->id}/timeline")->assertOk();

    expect(collect($response->json('data.0.photos'))->pluck('id')->all())
        ->toBe([$oldest->id, $middle->id, $newest->id]);
});

it('mantém a mesma ordem das fotos da timeline entre requisições', function (): void {
    $this->freezeTime();
    Storage::fake('clinical');
    config(['clinical.disk' => 'clinical']);

    $record = makeTimelineRecord($this, $this->professional);

    // Mesmo instante de criação: sem critério de desempate a ordem oscilaria.
    foreach (range(1, 8) as $ignored) {
        makeTimelinePhoto($record, ClinicalRecordPhotoType::Before, now());
    }

    Passport::actingAs($this->admin);

    $orders = collect(range(1, 3))->map(function (): array {
        $response = $this->getJson("/api/v1/clients/{$this->client->id}/timeline")->assertOk();

        return collect($response->json('data.0.photos'))->pluck('id')->all();
    });

    expect($orders->first())->toHaveCount(8);
    expect($orders->unique(fn (array $order) => json_encode($order)))->toHaveCount(1);
});

// ─── Recorte da linha do tempo por atendimento ───────────────────────────────

it('com appointment_id devolve apenas o prontuário daquele atendimento', function (): void {
    $target = makeTimelineRecord($this, $this->professional);
    $others = collect(range(1, 2))->map(fn (): ClinicalRecord => makeTimelineRecord($this, $this->professional));

    Passport::actingAs($this->admin);

    $response = $this->getJson("/api/v1/clients/{$this->client->id}/timeline?appointment_id={$target->appointment_id}")
        ->assertOk();

    expect(collect($response->json('data'))->pluck('id')->all())->toBe([$target->id]);
    expect(collect($response->json('data'))->pluck('id')->all())->not->toContain(...$others->pluck('id')->all());
});

it('a paginação reflete o recorte por atendimento', function (): void {
    $target = makeTimelineRecord($this, $this->professional);
    makeTimelineRecord($this, $this->professional);
    makeTimelineRecord($this, $this->professional);

    Passport::actingAs($this->admin);

    $this->getJson("/api/v1/clients/{$this->client->id}/timeline?appointment_id={$target->appointment_id}")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.total', 1);
});

it('sem appointment_id devolve a linha do tempo completa do paciente', function (): void {
    $records = collect(range(1, 3))->map(fn (): ClinicalRecord => makeTimelineRecord($this, $this->professional));

    Passport::actingAs($this->admin);

    $response = $this->getJson("/api/v1/clients/{$this->client->id}/timeline")
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('meta.total', 3)
        ->assertJsonPath('meta.per_page', 15);

    expect(collect($response->json('data'))->pluck('id')->sort()->values()->all())
        ->toBe($records->pluck('id')->sort()->values()->all());
});

it('appointment_id vazio equivale a não filtrar', function (): void {
    makeTimelineRecord($this, $this->professional);
    makeTimelineRecord($this, $this->professional);

    Passport::actingAs($this->admin);

    $unfiltered = $this->getJson("/api/v1/clients/{$this->client->id}/timeline")->assertOk()->json();
    $empty = $this->getJson("/api/v1/clients/{$this->client->id}/timeline?appointment_id=")->assertOk()->json();

    expect(collect($unfiltered['data'])->pluck('id')->all())->toHaveCount(2);
    expect($empty)->toBe($unfiltered);
});

it('appointment_id de atendimento de outro paciente devolve linha do tempo vazia', function (): void {
    makeTimelineRecord($this, $this->professional);

    $otherClient = makeTimelineMember($this->clinic->id, 'client');
    $otherAppointment = makeTimelineAppointment(
        $this->clinic,
        $this->professional,
        $otherClient,
        $this->procedure,
        AppointmentStatus::Completed,
    );
    ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $otherAppointment->id,
        'client_id' => $otherClient->id,
        'professional_id' => $this->professional->id,
    ]);

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    Passport::actingAs($this->admin);

    // 200 com coleção vazia: um 403/404 revelaria que o atendimento existe.
    $this->getJson("/api/v1/clients/{$this->client->id}/timeline?appointment_id={$otherAppointment->id}")
        ->assertOk()
        ->assertJsonCount(0, 'data')
        ->assertJsonPath('meta.total', 0);
});

it('appointment_id de atendimento de outra clínica devolve linha do tempo vazia', function (): void {
    makeTimelineRecord($this, $this->professional);

    $otherClinic = Clinic::factory()->create();
    $otherPro = makeTimelineMember($otherClinic->id, 'professional');
    $otherProcedure = Procedure::factory()->create(['clinic_id' => $otherClinic->id, 'duration_minutes' => 60]);
    $foreignAppointment = makeTimelineAppointment(
        $otherClinic,
        $otherPro,
        $this->client,
        $otherProcedure,
        AppointmentStatus::Completed,
    );
    ClinicalRecord::factory()->create([
        'clinic_id' => $otherClinic->id,
        'appointment_id' => $foreignAppointment->id,
        'client_id' => $this->client->id,
        'professional_id' => $otherPro->id,
    ]);

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    Passport::actingAs($this->admin);

    $this->getJson("/api/v1/clients/{$this->client->id}/timeline?appointment_id={$foreignAppointment->id}")
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

it('appointment_id de atendimento sem prontuário devolve linha do tempo vazia', function (): void {
    makeTimelineRecord($this, $this->professional);

    Passport::actingAs($this->admin);

    // O atendimento do cenário existe e é do paciente, mas não tem prontuário.
    $this->getJson("/api/v1/clients/{$this->client->id}/timeline?appointment_id={$this->appointment->id}")
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

it('appointment_id de atendimento inexistente devolve linha do tempo vazia', function (): void {
    makeTimelineRecord($this, $this->professional);

    Passport::actingAs($this->admin);

    $this->getJson("/api/v1/clients/{$this->client->id}/timeline?appointment_id=".Str::uuid()->toString())
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

it('rejeita appointment_id que não é uuid', function (string $malformed): void {
    Passport::actingAs($this->admin);

    $this->getJson("/api/v1/clients/{$this->client->id}/timeline?appointment_id=".urlencode($malformed))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('details.appointment_id', ['O campo appointment id deve ser um UUID válido.']);
})->with([
    'texto solto' => 'nao-e-uuid',
    'inteiro' => '42',
    'uuid truncado' => '9b1f8c2e-4d3a-4c5b-8e7f',
    'uuid com sufixo' => '9b1f8c2e-4d3a-4c5b-8e7f-1a2b3c4d5e6f7',
]);

it('appointment_id só com espaço equivale a não filtrar', function (): void {
    $records = collect(range(1, 2))->map(fn (): ClinicalRecord => makeTimelineRecord($this, $this->professional));

    Passport::actingAs($this->admin);

    $response = $this->getJson("/api/v1/clients/{$this->client->id}/timeline?appointment_id=".urlencode(' '))
        ->assertOk();

    expect(collect($response->json('data'))->pluck('id')->sort()->values()->all())
        ->toBe($records->pluck('id')->sort()->values()->all());
});

it('o recorte por atendimento não afrouxa o acesso do profissional ao paciente', function (): void {
    $strangerClient = makeTimelineMember($this->clinic->id, 'client');
    $strangerAppointment = makeTimelineAppointment(
        $this->clinic,
        $this->otherProfessional,
        $strangerClient,
        $this->procedure,
        AppointmentStatus::Completed,
    );
    ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $strangerAppointment->id,
        'client_id' => $strangerClient->id,
        'professional_id' => $this->otherProfessional->id,
    ]);

    Passport::actingAs($this->professional);

    $this->getJson("/api/v1/clients/{$strangerClient->id}/timeline?appointment_id={$strangerAppointment->id}")
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');
});

it('o recorte por atendimento não dá acesso a quem não pode ver prontuários', function (): void {
    $record = makeTimelineRecord($this, $this->professional);
    $receptionist = makeTimelineMember($this->clinic->id, 'receptionist');

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    Passport::actingAs($receptionist);

    $this->getJson("/api/v1/clients/{$this->client->id}/timeline?appointment_id={$record->appointment_id}")
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN');
});

it('o recorte por atendimento entrega o prontuário com o mesmo contrato de campos', function (): void {
    $record = makeTimelineRecord($this, $this->professional);

    Passport::actingAs($this->admin);

    $this->getJson("/api/v1/clients/{$this->client->id}/timeline?appointment_id={$record->appointment_id}")
        ->assertOk()
        ->assertJsonStructure([
            'data' => [
                ['id', 'date', 'procedure_name', 'professional_name', 'notes', 'notes_summary', 'photos', 'addenda'],
            ],
        ])
        ->assertJsonPath('data.0.id', $record->id);
});

it('mantém o nome do procedimento excluído na entrada da linha do tempo', function (): void {
    $record = makeTimelineRecord($this, $this->professional);

    $this->procedure->update(['name' => 'Massagem Descontinuada']);
    $this->procedure->delete();

    Passport::actingAs($this->admin);

    $this->getJson("/api/v1/clients/{$this->client->id}/timeline")
        ->assertOk()
        ->assertJsonPath('data.0.id', $record->id)
        ->assertJsonPath('data.0.procedure_name', 'Massagem Descontinuada');
});

// ─── Desempenho: sem N+1 ─────────────────────────────────────────────────────

it('não dispara queries proporcionais ao número de prontuários com adendos (sem N+1)', function (): void {
    $seed = function (int $records): void {
        for ($i = 0; $i < $records; $i++) {
            $record = makeTimelineRecord($this, $this->professional);
            ClinicalRecordAddendum::factory()->count(2)->create([
                'clinic_id' => $this->clinic->id,
                'clinical_record_id' => $record->id,
                'author_id' => $this->otherProfessional->id,
            ]);
        }
    };

    // Conta apenas as queries do carregamento de adendos e de seus autores:
    // o total geral inclui ruído (cache de permissões) irrelevante para N+1.
    $measure = function (int $expectedEntries): array {
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
        Passport::actingAs($this->admin);

        $queries = [];
        $listener = function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        };
        DB::listen($listener);

        $response = $this->getJson("/api/v1/clients/{$this->client->id}/timeline")->assertOk();

        // Pré-condição: a página traz mesmo os prontuários, cada um com adendos.
        expect($response->json('data'))->toHaveCount($expectedEntries);
        expect($response->json('data.0.addenda'))->toHaveCount(2);

        $collected = collect($queries);
        $queries = []; // Encerra a contribuição deste listener nas medições seguintes.

        return [
            'addenda' => $collected->filter(fn (string $sql) => str_contains($sql, 'clinical_record_addenda'))->count(),
            'users' => $collected->filter(
                fn (string $sql) => str_contains($sql, 'from "users"') && str_contains($sql, ' in (')
            )->count(),
        ];
    };

    $seed(2);
    $withTwo = $measure(2);

    $seed(6);
    $withEight = $measure(8);

    expect($withTwo['addenda'])->toBe(1);
    expect($withEight)->toBe($withTwo);
});

it('libera foto só no rascunho que o usuário pode escrever', function (): void {
    makeTimelineAppointment($this->clinic, $this->otherProfessional, $this->client, $this->procedure, AppointmentStatus::Completed);

    $ownDraft = makeTimelineRecord($this, $this->professional, ClinicalRecordStatus::Draft);
    $othersDraft = makeTimelineRecord($this, $this->otherProfessional, ClinicalRecordStatus::Draft);
    $finalized = makeTimelineRecord($this, $this->professional);

    $flags = function (User $actor): array {
        Passport::actingAs($actor);

        return collect($this->getJson("/api/v1/clients/{$this->client->id}/timeline")->assertOk()->json('data'))
            ->pluck('can_add_photos', 'id')
            ->all();
    };

    expect($flags($this->professional))->toMatchArray([
        $ownDraft->id => true,
        $othersDraft->id => false,
        $finalized->id => false,
    ]);

    expect($flags($this->admin))->toMatchArray([
        $ownDraft->id => true,
        $othersDraft->id => true,
        $finalized->id => false,
    ]);
});
