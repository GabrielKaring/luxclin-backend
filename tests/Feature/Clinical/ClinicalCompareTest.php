<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\ClinicalRecordPhotoType;
use App\Enums\ClinicalRecordStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\ClinicalRecord;
use App\Models\ClinicalRecordPhoto;
use App\Models\Procedure;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

/**
 * Slot horário determinístico e sempre novo.
 *
 * A tabela appointments tem constraint GiST que proíbe sobreposição de horário
 * por profissional; horário sorteado (padrão da factory) faz testes colidirem
 * de forma intermitente. Aqui cada agendamento cai em uma hora cheia distinta.
 */
function compareSlot(): CarbonImmutable
{
    static $slot = 0;

    return CarbonImmutable::parse('2026-01-05 08:00:00')->addHours($slot++);
}

function makeCompareMember(string $clinicId, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    $user = User::factory()->create(['clinic_id' => $clinicId, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

function makeCompareAppointment(
    Clinic $clinic,
    User $professional,
    User $client,
    Procedure $procedure,
    AppointmentStatus $status = AppointmentStatus::Completed,
    ?CarbonImmutable $startsAt = null,
): Appointment {
    $startsAt ??= compareSlot();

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
 * Sessão (agendamento efetivado + prontuário) do cliente do cenário.
 */
function makeCompareSession(
    object $ctx,
    ?User $professional = null,
    ?Procedure $procedure = null,
    ?User $client = null,
    ?Clinic $clinic = null,
    array $attributes = [],
): ClinicalRecord {
    $clinic ??= $ctx->clinic;
    $professional ??= $ctx->professional;
    $procedure ??= $ctx->procedure;
    $client ??= $ctx->client;

    $appointment = makeCompareAppointment($clinic, $professional, $client, $procedure);

    return ClinicalRecord::factory()->create(array_merge([
        'clinic_id' => $clinic->id,
        'appointment_id' => $appointment->id,
        'client_id' => $client->id,
        'professional_id' => $professional->id,
        'status' => ClinicalRecordStatus::Finalized,
    ], $attributes));
}

function makeComparePhoto(ClinicalRecord $record, ClinicalRecordPhotoType $type, array $attributes = []): ClinicalRecordPhoto
{
    return ClinicalRecordPhoto::factory()->create(array_merge([
        'clinic_id' => $record->clinic_id,
        'clinical_record_id' => $record->id,
        'type' => $type,
        'disk' => 'clinical',
    ], $attributes));
}

/**
 * Instante de expiração declarado na URL da foto, seja ela a URL temporária
 * nativa do object storage (`expiration`) ou a rota assinada da aplicação
 * (`expires`).
 */
function compareUrlExpiration(?string $url): int
{
    parse_str((string) parse_url((string) $url, PHP_URL_QUERY), $query);

    $expiration = $query['expiration'] ?? $query['expires'] ?? null;

    expect($expiration)->not->toBeNull('a URL da foto deve declarar quando expira');

    return (int) $expiration;
}

/**
 * Troca o disco clínico por um disco local sem URL temporária nativa — cenário
 * de dev/testes em que as fotos são servidas pela rota assinada da aplicação.
 */
function useServedClinicalDisk(): string
{
    $disk = 'clinical_served';

    Storage::fake($disk);

    $root = Storage::disk($disk)->path('');

    config([
        'clinical.disk' => $disk,
        "filesystems.disks.{$disk}" => [
            'driver' => 'local',
            'root' => $root,
            'throw' => true,
        ],
    ]);

    Storage::forgetDisk($disk);

    return $disk;
}

function compareUrl(string $clientId, ?string $a, ?string $b): string
{
    $query = array_filter(['session_a' => $a, 'session_b' => $b], fn (?string $v) => $v !== null);

    return "/api/v1/clients/{$clientId}/compare?".http_build_query($query);
}

beforeEach(function (): void {
    config(['clinical.disk' => 'clinical']);
    Storage::fake('clinical');

    $this->clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->admin = makeCompareMember($this->clinic->id, 'admin');
    $this->owner = makeCompareMember($this->clinic->id, 'owner');
    $this->professional = makeCompareMember($this->clinic->id, 'professional');
    $this->otherProfessional = makeCompareMember($this->clinic->id, 'professional');
    $this->receptionist = makeCompareMember($this->clinic->id, 'receptionist');
    $this->client = makeCompareMember($this->clinic->id, 'client');

    $this->procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'duration_minutes' => 60]);

    // Vínculo de atendimento do profissional principal com o cliente do cenário.
    $this->recordA = makeCompareSession($this);
    $this->recordB = makeCompareSession($this);
});

// ─── Formato da resposta ─────────────────────────────────────────────────────

it('devolve as duas sessões sob data.session_a e data.session_b com o contrato de campos', function (): void {
    Passport::actingAs($this->admin);

    $this->getJson(compareUrl($this->client->id, $this->recordA->id, $this->recordB->id))
        ->assertOk()
        ->assertJsonStructure([
            'data' => [
                'session_a' => ['id', 'date', 'procedure_name', 'before_photos', 'after_photos'],
                'session_b' => ['id', 'date', 'procedure_name', 'before_photos', 'after_photos'],
            ],
        ])
        ->assertJsonPath('data.session_a.id', $this->recordA->id)
        ->assertJsonPath('data.session_b.id', $this->recordB->id);
});

it('inclui professional_name nos dois lados da comparação', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->getJson(compareUrl($this->client->id, $this->recordA->id, $this->recordB->id))
        ->assertOk()
        ->assertJsonStructure([
            'data' => [
                'session_a' => ['professional_name'],
                'session_b' => ['professional_name'],
            ],
        ]);

    expect($response->json('data.session_a.professional_name'))->toBe($this->professional->name);
    expect($response->json('data.session_b.professional_name'))->toBe($this->professional->name);
});

it('identifica o profissional de cada lado ao comparar sessões de profissionais diferentes', function (): void {
    $this->professional->update(['name' => 'Dra. Helena Prado']);
    $this->otherProfessional->update(['name' => 'Dr. Ivo Salgado']);

    $fromColleague = makeCompareSession($this, professional: $this->otherProfessional);

    Passport::actingAs($this->admin);

    $this->getJson(compareUrl($this->client->id, $this->recordA->id, $fromColleague->id))
        ->assertOk()
        ->assertJsonPath('data.session_a.professional_name', 'Dra. Helena Prado')
        ->assertJsonPath('data.session_b.professional_name', 'Dr. Ivo Salgado');
});

it('documenta o comportamento com profissional removido: professional_name nulo', function (): void {
    $fromColleague = makeCompareSession($this, professional: $this->otherProfessional);
    $this->otherProfessional->delete();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    Passport::actingAs($this->admin);

    $this->getJson(compareUrl($this->client->id, $this->recordA->id, $fromColleague->id))
        ->assertOk()
        ->assertJsonPath('data.session_a.professional_name', $this->professional->name)
        ->assertJsonPath('data.session_b.professional_name', null);
});

it('expõe a data da sessão a partir do horário do atendimento', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->getJson(compareUrl($this->client->id, $this->recordA->id, $this->recordB->id))->assertOk();

    expect($response->json('data.session_a.date'))
        ->toBe($this->recordA->appointment->starts_at->toISOString());
    expect($response->json('data.session_b.date'))
        ->toBe($this->recordB->appointment->starts_at->toISOString());
});

it('separa as fotos da sessão em before_photos e after_photos', function (): void {
    $before = makeComparePhoto($this->recordA, ClinicalRecordPhotoType::Before);
    $after = makeComparePhoto($this->recordA, ClinicalRecordPhotoType::After);

    Passport::actingAs($this->admin);

    $response = $this->getJson(compareUrl($this->client->id, $this->recordA->id, $this->recordB->id))->assertOk();

    expect(collect($response->json('data.session_a.before_photos'))->pluck('id')->all())->toBe([$before->id]);
    expect(collect($response->json('data.session_a.after_photos'))->pluck('id')->all())->toBe([$after->id]);
    expect($response->json('data.session_a.before_photos.0.type'))->toBe(ClinicalRecordPhotoType::Before->value);
    expect($response->json('data.session_a.after_photos.0.type'))->toBe(ClinicalRecordPhotoType::After->value);
});

it('não mistura as fotos de um lado da comparação com as do outro', function (): void {
    $photoA = makeComparePhoto($this->recordA, ClinicalRecordPhotoType::Before);
    $photoB = makeComparePhoto($this->recordB, ClinicalRecordPhotoType::Before);

    Passport::actingAs($this->admin);

    $response = $this->getJson(compareUrl($this->client->id, $this->recordA->id, $this->recordB->id))->assertOk();

    expect(collect($response->json('data.session_a.before_photos'))->pluck('id')->all())->toBe([$photoA->id]);
    expect(collect($response->json('data.session_b.before_photos'))->pluck('id')->all())->toBe([$photoB->id]);
});

it('respeita a ordem enviada no request: session_a e session_b não são reordenadas', function (): void {
    Passport::actingAs($this->admin);

    // Ordem invertida em relação ao teste de contrato: o lado esquerdo é o recordB.
    $this->getJson(compareUrl($this->client->id, $this->recordB->id, $this->recordA->id))
        ->assertOk()
        ->assertJsonPath('data.session_a.id', $this->recordB->id)
        ->assertJsonPath('data.session_b.id', $this->recordA->id);
});

it('mostra o procedimento de cada lado ao comparar sessões de procedimentos diferentes', function (): void {
    $otherProcedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'name' => 'Peeling de diamante',
        'duration_minutes' => 60,
    ]);
    $this->procedure->update(['name' => 'Limpeza de pele']);

    $recordOther = makeCompareSession($this, procedure: $otherProcedure);

    Passport::actingAs($this->admin);

    $this->getJson(compareUrl($this->client->id, $this->recordA->id, $recordOther->id))
        ->assertOk()
        ->assertJsonPath('data.session_a.procedure_name', 'Limpeza de pele')
        ->assertJsonPath('data.session_b.procedure_name', 'Peeling de diamante');
});

it('mantém o nome do procedimento excluído nas sessões comparadas', function (): void {
    $this->procedure->update(['name' => 'Drenagem Descontinuada']);
    $this->procedure->delete();

    Passport::actingAs($this->admin);

    $this->getJson(compareUrl($this->client->id, $this->recordA->id, $this->recordB->id))
        ->assertOk()
        ->assertJsonPath('data.session_a.procedure_name', 'Drenagem Descontinuada')
        ->assertJsonPath('data.session_b.procedure_name', 'Drenagem Descontinuada');
});

// ─── URLs assinadas, resolução completa, validade de 1 hora ──────────────────

it('entrega a foto em resolução completa, apontando para arquivo distinto da miniatura', function (): void {
    $photo = makeComparePhoto($this->recordA, ClinicalRecordPhotoType::Before);

    Passport::actingAs($this->admin);

    $response = $this->getJson(compareUrl($this->client->id, $this->recordA->id, $this->recordB->id))->assertOk();

    $url = $response->json('data.session_a.before_photos.0.url');
    $thumbnail = $response->json('data.session_a.before_photos.0.thumbnail_url');

    expect($url)->toBeString()->toContain($photo->path);
    expect($thumbnail)->toContain($photo->thumbnail_path);
    expect($url)->not->toBe($thumbnail);
});

it('entrega as fotos por URL temporária com validade de 1 hora', function (): void {
    $this->freezeTime();
    makeComparePhoto($this->recordA, ClinicalRecordPhotoType::Before);

    Passport::actingAs($this->admin);

    $response = $this->getJson(compareUrl($this->client->id, $this->recordA->id, $this->recordB->id))->assertOk();

    expect(compareUrlExpiration($response->json('data.session_a.before_photos.0.url')))
        ->toBe(now()->addHour()->getTimestamp());
});

it('deriva a validade da URL da configuração clinical.photo_url_ttl', function (): void {
    $this->freezeTime();
    config(['clinical.photo_url_ttl' => 15]);
    makeComparePhoto($this->recordA, ClinicalRecordPhotoType::Before);

    Passport::actingAs($this->admin);

    $response = $this->getJson(compareUrl($this->client->id, $this->recordA->id, $this->recordB->id))->assertOk();

    expect(compareUrlExpiration($response->json('data.session_a.before_photos.0.url')))
        ->toBe(now()->addMinutes(15)->getTimestamp());
});

it('em disco sem URL temporária nativa, a foto só é servida por URL assinada', function (): void {
    $disk = useServedClinicalDisk();
    $photo = makeComparePhoto($this->recordA, ClinicalRecordPhotoType::Before, ['disk' => $disk]);

    Storage::disk($disk)->put($photo->path, 'CONTEUDO-RESOLUCAO-COMPLETA');
    Storage::disk($disk)->put($photo->thumbnail_path, 'CONTEUDO-MINIATURA');

    Passport::actingAs($this->admin);

    $url = $this->getJson(compareUrl($this->client->id, $this->recordA->id, $this->recordB->id))
        ->assertOk()
        ->json('data.session_a.before_photos.0.url');

    parse_str((string) parse_url((string) $url, PHP_URL_QUERY), $query);
    expect($query)->toHaveKeys(['expires', 'signature']);

    // A URL assinada entrega o arquivo em resolução completa, não a miniatura.
    expect($this->get($url)->assertOk()->streamedContent())->toBe('CONTEUDO-RESOLUCAO-COMPLETA');

    // Sem a assinatura o arquivo não é acessível.
    $this->get((string) parse_url((string) $url, PHP_URL_PATH))->assertForbidden();
});

it('a URL assinada da foto vale dentro da hora e deixa de valer depois dela', function (): void {
    $this->freezeTime();

    $disk = useServedClinicalDisk();
    $photo = makeComparePhoto($this->recordA, ClinicalRecordPhotoType::Before, ['disk' => $disk]);
    Storage::disk($disk)->put($photo->path, 'CONTEUDO');

    Passport::actingAs($this->admin);

    $url = $this->getJson(compareUrl($this->client->id, $this->recordA->id, $this->recordB->id))
        ->assertOk()
        ->json('data.session_a.before_photos.0.url');

    $this->travel(59)->minutes();
    $this->get($url)->assertOk();

    $this->travel(2)->minutes();
    $this->get($url)->assertForbidden();
});

// ─── Sessão fora do cliente responde 404 indistinguível ──────────────────────

it('responde 404 quando a sessão pertence a outro cliente da mesma clínica', function (): void {
    $otherClient = makeCompareMember($this->clinic->id, 'client');
    $foreign = makeCompareSession($this, client: $otherClient);

    Passport::actingAs($this->admin);

    $this->getJson(compareUrl($this->client->id, $this->recordA->id, $foreign->id))
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');
});

it('responde 404 quando a sessão pertence a outra clínica, mesmo referenciando o mesmo cliente', function (): void {
    $otherClinic = Clinic::factory()->create();
    $otherPro = makeCompareMember($otherClinic->id, 'professional');
    $otherProcedure = Procedure::factory()->create(['clinic_id' => $otherClinic->id, 'duration_minutes' => 60]);

    $foreign = makeCompareSession($this, professional: $otherPro, procedure: $otherProcedure, clinic: $otherClinic);

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    Passport::actingAs($this->admin);

    $this->getJson(compareUrl($this->client->id, $this->recordA->id, $foreign->id))
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');
});

it('responde 404 quando a sessão não existe', function (): void {
    Passport::actingAs($this->admin);

    $this->getJson(compareUrl($this->client->id, $this->recordA->id, Str::uuid()->toString()))
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');
});

it('responde 404 quando a sessão foi excluída (soft delete)', function (): void {
    $deleted = makeCompareSession($this);
    $deleted->delete();

    Passport::actingAs($this->admin);

    $this->getJson(compareUrl($this->client->id, $this->recordA->id, $deleted->id))
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');
});

it('responde 404 igualmente quando o id inválido vem em session_a', function (): void {
    $otherClient = makeCompareMember($this->clinic->id, 'client');
    $foreign = makeCompareSession($this, client: $otherClient);

    Passport::actingAs($this->admin);

    $this->getJson(compareUrl($this->client->id, $foreign->id, $this->recordA->id))
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');
});

it('não permite distinguir sessão de outro cliente, de outra clínica, inexistente ou excluída', function (): void {
    $otherClient = makeCompareMember($this->clinic->id, 'client');
    $fromOtherClient = makeCompareSession($this, client: $otherClient);

    $otherClinic = Clinic::factory()->create();
    $otherPro = makeCompareMember($otherClinic->id, 'professional');
    $otherProcedure = Procedure::factory()->create(['clinic_id' => $otherClinic->id, 'duration_minutes' => 60]);
    $fromOtherClinic = makeCompareSession($this, professional: $otherPro, procedure: $otherProcedure, clinic: $otherClinic);

    $softDeleted = makeCompareSession($this);
    $softDeleted->delete();

    $candidates = [
        'outro cliente' => $fromOtherClient->id,
        'outra clínica' => $fromOtherClinic->id,
        'inexistente' => Str::uuid()->toString(),
        'excluída' => $softDeleted->id,
    ];

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    Passport::actingAs($this->admin);

    $responses = [];

    foreach ($candidates as $label => $sessionId) {
        $response = $this->getJson(compareUrl($this->client->id, $this->recordA->id, $sessionId));

        expect($response->getStatusCode())->toBe(404, "caso: {$label}");

        $responses[$label] = $response->json();
    }

    // Corpo idêntico em todos os casos: o cliente da API não descobre se o
    // prontuário existe em outro lugar.
    expect(array_unique(array_map('json_encode', $responses)))->toHaveCount(1);
});

// ─── Acesso ──────────────────────────────────────────────────────────────────

it('exige autenticação', function (): void {
    $this->getJson(compareUrl($this->client->id, $this->recordA->id, $this->recordB->id))
        ->assertUnauthorized()
        ->assertJsonPath('code', 'UNAUTHENTICATED');
});

it('nega acesso a papel sem a permissão medical-records.view', function (string $role): void {
    Passport::actingAs($this->{$role});

    $this->getJson(compareUrl($this->client->id, $this->recordA->id, $this->recordB->id))
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN');
})->with([
    'recepcionista' => 'receptionist',
    'cliente' => 'client',
]);

it('admin e owner comparam sessões de qualquer cliente da clínica', function (string $role): void {
    Passport::actingAs($this->{$role});

    $this->getJson(compareUrl($this->client->id, $this->recordA->id, $this->recordB->id))
        ->assertOk()
        ->assertJsonPath('data.session_a.id', $this->recordA->id);
})->with([
    'admin' => 'admin',
    'owner' => 'owner',
]);

it('profissional compara sessões de cliente que atendeu', function (): void {
    Passport::actingAs($this->professional);

    $this->getJson(compareUrl($this->client->id, $this->recordA->id, $this->recordB->id))
        ->assertOk()
        ->assertJsonPath('data.session_a.id', $this->recordA->id);
});

it('profissional que atendeu o cliente compara sessões conduzidas por colega', function (): void {
    $fromColleague = makeCompareSession($this, professional: $this->otherProfessional);

    Passport::actingAs($this->professional);

    $this->getJson(compareUrl($this->client->id, $this->recordA->id, $fromColleague->id))
        ->assertOk()
        ->assertJsonPath('data.session_b.id', $fromColleague->id);
});

it('profissional que nunca atendeu o cliente recebe 404', function (): void {
    Passport::actingAs($this->otherProfessional);

    $this->getJson(compareUrl($this->client->id, $this->recordA->id, $this->recordB->id))
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');
});

it('agendamento apenas pendente não habilita o profissional a comparar sessões', function (): void {
    makeCompareAppointment(
        $this->clinic,
        $this->otherProfessional,
        $this->client,
        $this->procedure,
        AppointmentStatus::Pending,
    );

    Passport::actingAs($this->otherProfessional);

    $this->getJson(compareUrl($this->client->id, $this->recordA->id, $this->recordB->id))
        ->assertNotFound();
});

it('não compara sessões de cliente de outra clínica', function (): void {
    $otherClinic = Clinic::factory()->create();
    $otherClient = makeCompareMember($otherClinic->id, 'client');
    $otherPro = makeCompareMember($otherClinic->id, 'professional');
    $otherProcedure = Procedure::factory()->create(['clinic_id' => $otherClinic->id, 'duration_minutes' => 60]);

    $first = makeCompareSession($this, professional: $otherPro, procedure: $otherProcedure, client: $otherClient, clinic: $otherClinic);
    $second = makeCompareSession($this, professional: $otherPro, procedure: $otherProcedure, client: $otherClient, clinic: $otherClinic);

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    Passport::actingAs($this->admin);

    $this->getJson(compareUrl($otherClient->id, $first->id, $second->id))
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');
});

// ─── Validação ───────────────────────────────────────────────────────────────

it('rejeita requisição sem os parâmetros obrigatórios', function (?string $a, ?string $b, array $invalid): void {
    Passport::actingAs($this->admin);

    $a = $a === 'valid' ? $this->recordA->id : $a;
    $b = $b === 'valid' ? $this->recordB->id : $b;

    $response = $this->getJson(compareUrl($this->client->id, $a, $b))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR');

    expect($response->json('details'))->toHaveKeys($invalid);
})->with([
    'sem session_a' => [null, 'valid', ['session_a']],
    'sem session_b' => ['valid', null, ['session_b']],
    'sem nenhum dos dois' => [null, null, ['session_a', 'session_b']],
]);

it('rejeita id de sessão que não é um uuid', function (string $malformed): void {
    Passport::actingAs($this->admin);

    $this->getJson(compareUrl($this->client->id, $this->recordA->id, $malformed))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('details.session_b.0', fn ($message) => is_string($message));
})->with([
    'texto solto' => 'nao-e-uuid',
    'inteiro' => '42',
    'uuid truncado' => '9b1f8c2e-4d3a-4c5b-8e7f',
    'vazio' => ' ',
]);

it('rejeita comparação de uma sessão com ela mesma', function (): void {
    Passport::actingAs($this->admin);

    $this->getJson(compareUrl($this->client->id, $this->recordA->id, $this->recordA->id))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('details.session_b.0', fn ($message) => is_string($message));
});

it('rejeita a mesma sessão enviada com caixas diferentes', function (): void {
    Passport::actingAs($this->admin);

    $this->getJson(compareUrl($this->client->id, $this->recordA->id, Str::upper($this->recordA->id)))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('details.session_b.0', fn ($message) => is_string($message));
});

it('aceita uuid válido em maiúsculas de sessão existente do cliente', function (): void {
    Passport::actingAs($this->admin);

    $this->getJson(compareUrl($this->client->id, Str::upper($this->recordA->id), $this->recordB->id))
        ->assertOk()
        ->assertJsonPath('data.session_a.id', $this->recordA->id)
        ->assertJsonPath('data.session_b.id', $this->recordB->id);
});

// ─── Bordas ──────────────────────────────────────────────────────────────────

it('inclui na comparação prontuário ainda em rascunho', function (): void {
    $draft = makeCompareSession($this, attributes: ['status' => ClinicalRecordStatus::Draft, 'finalized_at' => null]);

    Passport::actingAs($this->admin);

    $this->getJson(compareUrl($this->client->id, $draft->id, $this->recordB->id))
        ->assertOk()
        ->assertJsonPath('data.session_a.id', $draft->id);
});

it('devolve arrays vazios quando a sessão não tem nenhuma foto', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->getJson(compareUrl($this->client->id, $this->recordA->id, $this->recordB->id))->assertOk();

    expect($response->json('data.session_a.before_photos'))->toBeArray()->toBeEmpty();
    expect($response->json('data.session_a.after_photos'))->toBeArray()->toBeEmpty();
    expect($response->json('data.session_b.before_photos'))->toBeArray()->toBeEmpty();
    expect($response->json('data.session_b.after_photos'))->toBeArray()->toBeEmpty();
});

it('devolve after_photos vazio quando a sessão só tem fotos de before', function (): void {
    $before = makeComparePhoto($this->recordA, ClinicalRecordPhotoType::Before);

    Passport::actingAs($this->admin);

    $response = $this->getJson(compareUrl($this->client->id, $this->recordA->id, $this->recordB->id))->assertOk();

    expect(collect($response->json('data.session_a.before_photos'))->pluck('id')->all())->toBe([$before->id]);
    expect($response->json('data.session_a.after_photos'))->toBeArray()->toBeEmpty();
});

it('devolve before_photos vazio quando a sessão só tem fotos de after', function (): void {
    $after = makeComparePhoto($this->recordA, ClinicalRecordPhotoType::After);

    Passport::actingAs($this->admin);

    $response = $this->getJson(compareUrl($this->client->id, $this->recordA->id, $this->recordB->id))->assertOk();

    expect(collect($response->json('data.session_a.after_photos'))->pluck('id')->all())->toBe([$after->id]);
    expect($response->json('data.session_a.before_photos'))->toBeArray()->toBeEmpty();
});

it('mantém a mesma ordem das fotos entre requisições', function (): void {
    $this->freezeTime();

    // Mesmo instante de criação: sem critério de desempate a ordem oscilaria.
    foreach (range(1, 6) as $ignored) {
        makeComparePhoto($this->recordA, ClinicalRecordPhotoType::Before, ['created_at' => now()]);
        makeComparePhoto($this->recordA, ClinicalRecordPhotoType::After, ['created_at' => now()]);
    }

    Passport::actingAs($this->admin);

    $orders = collect(range(1, 3))->map(function (): array {
        $response = $this->getJson(compareUrl($this->client->id, $this->recordA->id, $this->recordB->id))->assertOk();

        return [
            'before' => collect($response->json('data.session_a.before_photos'))->pluck('id')->all(),
            'after' => collect($response->json('data.session_a.after_photos'))->pluck('id')->all(),
        ];
    });

    expect($orders->first()['before'])->toHaveCount(6);
    expect($orders->first()['after'])->toHaveCount(6);
    expect($orders->unique(fn (array $order) => json_encode($order)))->toHaveCount(1);
});

// ─── Desempenho ──────────────────────────────────────────────────────────────

it('não dispara queries proporcionais ao número de fotos (sem N+1)', function (): void {
    $measure = function (ClinicalRecord $a, ClinicalRecord $b, int $expectedPhotos): int {
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
        Passport::actingAs($this->admin);

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $response = $this->getJson(compareUrl($this->client->id, $a->id, $b->id))->assertOk();

        // Pré-condição: as fotos realmente foram renderizadas.
        expect($response->json('data.session_a.before_photos'))->toHaveCount($expectedPhotos);
        expect($response->json('data.session_b.before_photos'))->toHaveCount($expectedPhotos);

        $collected = collect($queries);
        $queries = [];

        return $collected->filter(fn (string $sql) => str_contains($sql, 'clinical_record_photos')
            || str_contains($sql, 'from "procedures"')
            || str_contains($sql, 'from "appointments"'))->count();
    };

    foreach (range(1, 2) as $ignored) {
        makeComparePhoto($this->recordA, ClinicalRecordPhotoType::Before);
        makeComparePhoto($this->recordB, ClinicalRecordPhotoType::Before);
    }

    $withFewPhotos = $measure($this->recordA, $this->recordB, 2);

    $heavyA = makeCompareSession($this);
    $heavyB = makeCompareSession($this);

    foreach (range(1, 10) as $ignored) {
        makeComparePhoto($heavyA, ClinicalRecordPhotoType::Before);
        makeComparePhoto($heavyB, ClinicalRecordPhotoType::Before);
    }

    $withManyPhotos = $measure($heavyA, $heavyB, 10);

    expect($withManyPhotos)->toBe($withFewPhotos);
});
