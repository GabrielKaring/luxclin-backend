<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\DataSubjectRequestStatus;
use App\Enums\PortalLinkRequestStatus;
use App\Models\Appointment;
use App\Models\ClientAlert;
use App\Models\ClientDocument;
use App\Models\ClientNote;
use App\Models\Clinic;
use App\Models\ClinicalRecord;
use App\Models\ClinicalRecordPhoto;
use App\Models\DataSubjectRequest;
use App\Models\PortalLinkRequest;
use App\Models\Procedure;
use App\Models\User;
use App\Repositories\Contracts\PrivacyAuditRepositoryInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const EXPUNGE_ORIGINAL_PII = [
    'name' => 'Marcela Tavares Quintino',
    'email' => 'marcela.quintino@exemplo.com',
    'cpf' => '111.222.333-44',
    'phone' => '(11) 99999-8888',
    'birth_date' => '1990-05-10',
    'gender' => 'female',
    'guardian_name' => 'Rogério Quintino Responsável',
    'guardian_cpf' => '555.666.777-88',
];

const EXPUNGE_PREVIOUS_PII = [
    'name' => 'Marcela Quintino Antiga',
    'email' => 'marcela.antiga@exemplo.com',
    'pending_email' => 'marcela.pendente@exemplo.com',
    'cpf' => '999.888.777-66',
    'phone' => '(21) 98888-7777',
    'birth_date' => '1985-01-20',
    'gender' => 'other',
    'guardian_name' => 'Tutora Antiga Quintino',
    'guardian_cpf' => '444.333.222-11',
];

const EXPUNGE_DOCUMENT_NAMES = ['Laudo Marcela Quintino.pdf', 'Exame sigiloso Quintino.pdf'];

const EXPUNGE_PHOTO_NAME = 'marcela-quintino-rosto-antes.jpg';

const EXPUNGE_FREE_TEXTS = ['Marcela Quintino relatou alergia a dipirona', 'Marcela Quintino corrigiu: alergia a ibuprofeno'];

const EXPUNGE_CANCELLATION_REASONS = ['Marcela Quintino internada com pneumonia', 'Marcela Quintino iniciou quimioterapia'];

const EXPUNGE_FREE_TEXT_KINDS = [
    'nota' => [ClientNote::class, 'content'],
    'alerta' => [ClientAlert::class, 'description'],
];

function expungeClient(Clinic $clinic, array $attributes = []): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);
    $client = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true, ...$attributes]);
    $client->assignRole('client');

    return $client;
}

function expungeActor(Clinic $clinic, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);
    $actor = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $actor->assignRole($role);

    return $actor;
}

function expungeDocument(Clinic $clinic, User $client, string $name): ClientDocument
{
    return ClientDocument::factory()->create([
        'clinic_id' => $clinic->id,
        'client_id' => $client->id,
        'name' => $name,
    ]);
}

function expungePhoto(Clinic $clinic, User $client, string $originalName): ClinicalRecordPhoto
{
    $record = ClinicalRecord::factory()->create([
        'clinic_id' => $clinic->id,
        'client_id' => $client->id,
        'professional_id' => User::factory()->create(['clinic_id' => $clinic->id])->id,
    ]);

    return ClinicalRecordPhoto::factory()->create([
        'clinic_id' => $clinic->id,
        'clinical_record_id' => $record->id,
        'disk' => config('clinical.disk'),
        'original_name' => $originalName,
    ]);
}

function expungeFreeText(Clinic $clinic, User $client, string $kind, string $text): Model
{
    [$model, $key] = EXPUNGE_FREE_TEXT_KINDS[$kind];
    $extra = $model === ClientNote::class ? ['author_id' => User::factory()->create(['clinic_id' => $clinic->id])->id] : [];

    return $model::factory()->create(['clinic_id' => $clinic->id, 'client_id' => $client->id, $key => $text, ...$extra]);
}

function expungeAppointment(Clinic $clinic, User $client, string $cancellationReason): Appointment
{
    $appointment = Appointment::factory()->create([
        'clinic_id' => $clinic->id,
        'client_id' => $client->id,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $clinic->id])->id,
    ]);
    $appointment->update(['status' => AppointmentStatus::Cancelled, 'cancelled_at' => now(), 'cancellation_reason' => $cancellationReason]);

    return $appointment;
}

function expungeLogsOf(string $subjectType, string $subjectId): Collection
{
    return Activity::query()
        ->where('subject_type', $subjectType)
        ->where('subject_id', $subjectId)
        ->orderBy('id')
        ->get();
}

function expungeForgetCreatedLog(Model $subject): void
{
    Activity::query()
        ->where('subject_type', $subject->getMorphClass())
        ->where('subject_id', $subject->getKey())
        ->where('event', 'created')
        ->delete();
}

function expungeRawRows(array $subjectIds): array
{
    return DB::table('activity_log')->whereIn('subject_id', $subjectIds)->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all();
}

beforeEach(function (): void {
    Storage::fake(config('clinical.disk'));

    $this->clinic = Clinic::factory()->create();
    $this->client = expungeClient($this->clinic, EXPUNGE_ORIGINAL_PII);
    $this->client->update(EXPUNGE_PREVIOUS_PII);
    $this->admin = expungeActor($this->clinic, 'admin');

    $this->request = DataSubjectRequest::factory()->deletion()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
    ]);
});

describe('expurgo do histórico do titular na anonimização', function (): void {
    it('remove do histórico do titular todos os valores de PII já gravados, mantendo linhas, eventos, causer e chaves sem PII', function (): void {
        $before = expungeLogsOf($this->client->getMorphClass(), $this->client->id)
            ->map(fn (Activity $log): array => [$log->id, $log->event, $log->description, $log->causer_type, $log->causer_id])
            ->all();

        Passport::actingAs($this->admin);

        $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")->assertOk();

        $logs = expungeLogsOf($this->client->getMorphClass(), $this->client->id);

        expect($logs->whereIn('id', array_column($before, 0))->map(fn (Activity $log): array => [$log->id, $log->event, $log->description, $log->causer_type, $log->causer_id])->values()->all())->toBe($before)
            ->and($logs->pluck('event')->all())->toContain('created', 'updated');

        $properties = $logs->map(fn (Activity $log): string => $log->properties->toJson(JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))->implode("\n");

        foreach ([...array_values(EXPUNGE_ORIGINAL_PII), ...array_values(EXPUNGE_PREVIOUS_PII)] as $value) {
            expect($properties)->not->toContain($value);
        }

        $created = $logs->firstWhere('event', 'created')->properties['attributes'];

        expect($created)->toHaveKeys(['clinic_id', 'is_active'])
            ->and($created['clinic_id'])->toBe($this->clinic->id)
            ->and($created)->not->toHaveKeys(array_keys(EXPUNGE_ORIGINAL_PII));
    });

    it('remove o nome dos documentos do titular de todos os logs deles, mantendo categoria e titular', function (): void {
        $document = expungeDocument($this->clinic, $this->client, EXPUNGE_DOCUMENT_NAMES[0]);
        $document->update(['name' => EXPUNGE_DOCUMENT_NAMES[1]]);

        Passport::actingAs($this->admin);

        $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")->assertOk();

        $logs = expungeLogsOf($document->getMorphClass(), $document->id);
        $properties = $logs->map(fn (Activity $log): string => $log->properties->toJson(JSON_UNESCAPED_UNICODE))->implode("\n");

        expect($logs->pluck('event')->all())->toBe(['created', 'updated', 'deleted'])
            ->and($properties)->not->toContain(EXPUNGE_DOCUMENT_NAMES[0])
            ->and($properties)->not->toContain(EXPUNGE_DOCUMENT_NAMES[1]);

        foreach (['created' => 'attributes', 'deleted' => 'old'] as $event => $section) {
            $values = $logs->firstWhere('event', $event)->properties[$section];

            expect($values)->toHaveKeys(['category', 'client_id'])
                ->and($values['client_id'])->toBe($this->client->id);
        }
    });

    it('remove o nome original das fotos do titular de todos os logs delas, mantendo tipo e prontuário', function (): void {
        $photo = expungePhoto($this->clinic, $this->client, EXPUNGE_PHOTO_NAME);

        Passport::actingAs($this->admin);

        $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")->assertOk();

        $logs = expungeLogsOf($photo->getMorphClass(), $photo->id);

        expect($logs->pluck('event')->all())->toBe(['created', 'deleted'])
            ->and($logs->map(fn (Activity $log): string => $log->properties->toJson())->implode("\n"))->not->toContain(EXPUNGE_PHOTO_NAME);

        foreach (['created' => 'attributes', 'deleted' => 'old'] as $event => $section) {
            $values = $logs->firstWhere('event', $event)->properties[$section];

            expect($values)->toHaveKeys(['type', 'clinical_record_id'])
                ->and($values['clinical_record_id'])->toBe($photo->clinical_record_id);
        }
    });

    it('remove o nome original da foto de prontuário excluído do titular do log de criação e do log de exclusão gravado pelo ato', function (): void {
        $photo = expungePhoto($this->clinic, $this->client, EXPUNGE_PHOTO_NAME);
        ClinicalRecord::query()->findOrFail($photo->clinical_record_id)->delete();

        expect(expungeLogsOf($photo->getMorphClass(), $photo->id)->sole()->properties->toJson())->toContain(EXPUNGE_PHOTO_NAME);

        Passport::actingAs($this->admin);

        $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")->assertOk();

        $logs = expungeLogsOf($photo->getMorphClass(), $photo->id);

        expect($logs->pluck('event')->all())->toBe(['created', 'deleted'])
            ->and($logs->map(fn (Activity $log): string => $log->properties->toJson())->implode("\n"))->not->toContain(EXPUNGE_PHOTO_NAME)
            ->and($logs->firstWhere('event', 'deleted')->properties['old']['clinical_record_id'])->toBe($photo->clinical_record_id);
    });

    it('não altera nenhum log de outro titular da mesma clínica nem de titular de outra clínica', function (): void {
        $neighbour = expungeClient($this->clinic, ['name' => 'Vizinha Mesma Clínica']);
        $neighbour->update(['name' => 'Vizinha Renomeada']);
        $neighbourDocument = expungeDocument($this->clinic, $neighbour, 'Laudo da vizinha.pdf');
        $neighbourPhoto = expungePhoto($this->clinic, $neighbour, 'vizinha.jpg');

        $otherClinic = Clinic::factory()->create();
        $stranger = expungeClient($otherClinic, ['name' => 'Titular Outra Clínica']);
        $strangerDocument = expungeDocument($otherClinic, $stranger, 'Laudo de outra clínica.pdf');
        $strangerDocument->update(['name' => 'Laudo de outra clínica renomeado.pdf']);
        $strangerPhoto = expungePhoto($otherClinic, $stranger, 'outra-clinica.jpg');

        $freeTexts = [];
        foreach ([[$this->clinic, $neighbour], [$otherClinic, $stranger]] as [$clinic, $owner]) {
            foreach (array_keys(EXPUNGE_FREE_TEXT_KINDS) as $kind) {
                $item = expungeFreeText($clinic, $owner, $kind, EXPUNGE_FREE_TEXTS[0]);
                $item->update([EXPUNGE_FREE_TEXT_KINDS[$kind][1] => EXPUNGE_FREE_TEXTS[1]]);
                $freeTexts[] = $item->id;
            }
        }

        $appointments = [
            expungeAppointment($this->clinic, $neighbour, EXPUNGE_CANCELLATION_REASONS[0])->id,
            expungeAppointment($otherClinic, $stranger, EXPUNGE_CANCELLATION_REASONS[1])->id,
        ];

        $untouched = [$neighbour->id, $neighbourDocument->id, $neighbourPhoto->id, $stranger->id, $strangerDocument->id, $strangerPhoto->id, ...$freeTexts, ...$appointments];
        $before = expungeRawRows($untouched);

        Passport::actingAs($this->admin);

        $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")->assertOk();

        expect($before)->not->toBeEmpty()
            ->and(expungeRawRows($untouched))->toBe($before);
    });
});

describe('expurgo do motivo de cancelamento dos agendamentos do titular', function (): void {
    it('remove o motivo de cancelamento de old e attributes nos logs de criação, atualização e exclusão do agendamento excluído do titular, mantendo as outras chaves', function (): void {
        $appointment = Appointment::factory()->create([
            'clinic_id' => $this->clinic->id,
            'client_id' => $this->client->id,
            'procedure_id' => Procedure::factory()->create(['clinic_id' => $this->clinic->id])->id,
            'cancellation_reason' => EXPUNGE_CANCELLATION_REASONS[0],
        ]);
        $appointment->update(['status' => AppointmentStatus::Cancelled, 'cancelled_at' => now(), 'cancellation_reason' => EXPUNGE_CANCELLATION_REASONS[1]]);
        $appointment->delete();

        Passport::actingAs($this->admin);

        $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")->assertOk();

        $logs = expungeLogsOf($appointment->getMorphClass(), $appointment->id);

        expect($logs->pluck('event')->all())->toBe(['created', 'updated', 'deleted']);

        foreach ($logs as $log) {
            foreach (['old', 'attributes'] as $section) {
                expect($log->properties[$section] ?? [])->not->toHaveKey('cancellation_reason');
            }
        }

        expect($logs->firstWhere('event', 'created')->properties['attributes'])->toHaveKeys(['status', 'starts_at', 'price'])
            ->and($logs->firstWhere('event', 'updated')->properties['old'])->toHaveKeys(['status', 'cancelled_at'])
            ->and($logs->firstWhere('event', 'updated')->properties['attributes'])->toMatchArray(['status' => AppointmentStatus::Cancelled->value])
            ->and($logs->firstWhere('event', 'deleted')->properties['old'])->toHaveKeys(['status', 'cancelled_at', 'late_cancellation']);
    });
});

describe('autoria da conclusão da solicitação', function (): void {
    it('grava o log de conclusão da solicitação com o executor como causer, sem mudar o formato das properties', function (string $role, string $action): void {
        $actor = $role === 'admin' ? $this->admin : expungeActor($this->clinic, $role);
        $request = $action === 'anonymize'
            ? $this->request
            : DataSubjectRequest::factory()->create(['clinic_id' => $this->clinic->id, 'client_id' => $this->client->id]);

        Passport::actingAs($actor);

        $this->postJson("/api/v1/privacy/requests/{$request->id}/{$action}")->assertOk();

        $conclusion = Activity::query()
            ->where('subject_type', $request->getMorphClass())
            ->where('subject_id', $request->id)
            ->where('event', 'updated')
            ->sole();

        expect($conclusion->causer_type)->toBe($actor->getMorphClass())
            ->and($conclusion->causer_id)->toBe($actor->id)
            ->and(array_keys($conclusion->properties['attributes']))->toEqualCanonicalizing(['status', 'executed_by', 'executed_at'])
            ->and($conclusion->properties['attributes']['executed_by'])->toBe($actor->id)
            ->and($conclusion->properties['attributes']['status'])->toBe(DataSubjectRequestStatus::Completed->value)
            ->and($conclusion->properties['attributes']['executed_at'])->not->toBeNull();
    })->with(['admin'])->with(['anonymize', 'export']);
});

describe('expurgo chamado direto no repositório', function (): void {
    it('expurga sem usuário autenticado e uma segunda execução não altera nenhuma linha', function (): void {
        $document = expungeDocument($this->clinic, $this->client, EXPUNGE_DOCUMENT_NAMES[0]);
        $photo = expungePhoto($this->clinic, $this->client, EXPUNGE_PHOTO_NAME);
        $subjects = [$this->client->id, $document->id, $photo->id];

        $repository = app(PrivacyAuditRepositoryInterface::class);

        expect(auth('api')->check())->toBeFalse();

        $repository->expungeSubjectPii($this->client);

        $firstRun = expungeRawRows($subjects);
        $serialized = json_encode(array_column($firstRun, 'properties'), JSON_UNESCAPED_UNICODE);

        expect($serialized)->not->toContain(EXPUNGE_PREVIOUS_PII['name'])
            ->and($serialized)->not->toContain(EXPUNGE_DOCUMENT_NAMES[0])
            ->and($serialized)->not->toContain(EXPUNGE_PHOTO_NAME);

        $this->travel(1)->hour();

        $repository->expungeSubjectPii($this->client->fresh());

        expect(expungeRawRows($subjects))->toBe($firstRun);
    });
});

describe('expurgo do motivo de cancelamento chamado direto no repositório', function (): void {
    it('expurga o motivo de cancelamento do titular com um usuário autenticado de outra clínica', function (): void {
        $appointment = expungeAppointment($this->clinic, $this->client, EXPUNGE_CANCELLATION_REASONS[0]);

        Passport::actingAs(expungeActor(Clinic::factory()->create(), 'admin'));

        app(PrivacyAuditRepositoryInterface::class)->expungeSubjectPii($this->client);

        $updated = expungeLogsOf($appointment->getMorphClass(), $appointment->id)->firstWhere('event', 'updated')->properties;

        expect($updated['attributes'])->not->toHaveKey('cancellation_reason')
            ->and($updated['attributes'])->toHaveKey('status')
            ->and($updated['old'])->not->toHaveKey('cancellation_reason');
    });
});

describe('expurgo de documento e foto sem log de criação', function (): void {
    it('remove o nome do documento do titular dos logs de atualização e exclusão quando o log de criação não existe', function (): void {
        $document = expungeDocument($this->clinic, $this->client, EXPUNGE_DOCUMENT_NAMES[0]);
        $document->update(['name' => EXPUNGE_DOCUMENT_NAMES[1]]);
        expungeForgetCreatedLog($document);

        Passport::actingAs($this->admin);

        $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")->assertOk();

        $logs = expungeLogsOf($document->getMorphClass(), $document->id);
        $properties = $logs->map(fn (Activity $log): string => $log->properties->toJson(JSON_UNESCAPED_UNICODE))->implode("\n");

        expect($logs->pluck('event')->all())->toBe(['updated', 'deleted'])
            ->and($properties)->not->toContain(EXPUNGE_DOCUMENT_NAMES[0])
            ->and($properties)->not->toContain(EXPUNGE_DOCUMENT_NAMES[1])
            ->and($logs->firstWhere('event', 'deleted')->properties['old']['client_id'])->toBe($this->client->id);
    });

    it('remove o nome original da foto do titular do log de exclusão quando o log de criação não existe', function (): void {
        $photo = expungePhoto($this->clinic, $this->client, EXPUNGE_PHOTO_NAME);
        expungeForgetCreatedLog($photo);

        Passport::actingAs($this->admin);

        $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")->assertOk();

        $logs = expungeLogsOf($photo->getMorphClass(), $photo->id);

        expect($logs->pluck('event')->all())->toBe(['deleted'])
            ->and($logs->sole()->properties->toJson())->not->toContain(EXPUNGE_PHOTO_NAME)
            ->and($logs->sole()->properties['old']['clinical_record_id'])->toBe($photo->clinical_record_id);
    });

    it('não altera documento nem foto excluídos de outro titular ou de outra clínica que também não têm log de criação', function (): void {
        $neighbour = expungeClient($this->clinic, ['name' => 'Vizinha Mesma Clínica']);
        $neighbourDocument = expungeDocument($this->clinic, $neighbour, 'Laudo da vizinha.pdf');
        $neighbourDocument->update(['name' => 'Laudo da vizinha renomeado.pdf']);
        $neighbourPhoto = expungePhoto($this->clinic, $neighbour, 'vizinha.jpg');

        $otherClinic = Clinic::factory()->create();
        $stranger = expungeClient($otherClinic, ['name' => 'Titular Outra Clínica']);
        $strangerDocument = expungeDocument($otherClinic, $stranger, 'Laudo de outra clínica.pdf');
        $strangerPhoto = expungePhoto($otherClinic, $stranger, 'outra-clinica.jpg');

        foreach ([$neighbourDocument, $neighbourPhoto, $strangerDocument, $strangerPhoto] as $subject) {
            expungeForgetCreatedLog($subject);
            $subject->delete();
        }

        $untouched = [$neighbourDocument->id, $neighbourPhoto->id, $strangerDocument->id, $strangerPhoto->id];
        $before = expungeRawRows($untouched);

        Passport::actingAs($this->admin);

        $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")->assertOk();

        expect(array_column($before, 'event'))->toContain('deleted')
            ->and(expungeRawRows($untouched))->toBe($before);
    });

    it('expurga pelo repositório documento e foto que só têm log de exclusão e uma segunda execução não altera nenhuma linha', function (): void {
        $document = expungeDocument($this->clinic, $this->client, EXPUNGE_DOCUMENT_NAMES[0]);
        $photo = expungePhoto($this->clinic, $this->client, EXPUNGE_PHOTO_NAME);

        foreach ([$document, $photo] as $subject) {
            expungeForgetCreatedLog($subject);
            $subject->delete();
        }

        $repository = app(PrivacyAuditRepositoryInterface::class);

        $repository->expungeSubjectPii($this->client);

        $firstRun = expungeRawRows([$document->id, $photo->id]);
        $serialized = json_encode(array_column($firstRun, 'properties'), JSON_UNESCAPED_UNICODE);

        expect(array_column($firstRun, 'event'))->toBe(['deleted', 'deleted'])
            ->and($serialized)->not->toContain(EXPUNGE_DOCUMENT_NAMES[0])
            ->and($serialized)->not->toContain(EXPUNGE_PHOTO_NAME);

        $this->travel(1)->hour();

        $repository->expungeSubjectPii($this->client->fresh());

        expect(expungeRawRows([$document->id, $photo->id]))->toBe($firstRun);
    });
});

describe('expurgo do texto livre de nota e alerta do titular', function (): void {
    it('remove o texto atual e o anterior da :dataset de todos os logs dela, mantendo as linhas e as chaves sem texto', function (string $kind): void {
        [, $key] = EXPUNGE_FREE_TEXT_KINDS[$kind];
        $item = expungeFreeText($this->clinic, $this->client, $kind, EXPUNGE_FREE_TEXTS[0]);
        $item->update([$key => EXPUNGE_FREE_TEXTS[1]]);
        $before = expungeLogsOf($item->getMorphClass(), $item->id)->pluck('event', 'id')->all();

        Passport::actingAs($this->admin);

        $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")->assertOk();

        $logs = expungeLogsOf($item->getMorphClass(), $item->id);
        $properties = $logs->map(fn (Activity $log): string => $log->properties->toJson(JSON_UNESCAPED_UNICODE))->implode("\n");
        $created = $logs->firstWhere('event', 'created')->properties['attributes'];

        expect($logs->pluck('event', 'id')->all())->toBe($before)
            ->and($before)->toBe(array_combine(array_keys($before), ['created', 'updated']))
            ->and($properties)->not->toContain(EXPUNGE_FREE_TEXTS[0])
            ->and($properties)->not->toContain(EXPUNGE_FREE_TEXTS[1])
            ->and($created)->not->toHaveKey($key)
            ->and($created['client_id'])->toBe($this->client->id)
            ->and($created)->toMatchArray($kind === 'nota' ? ['author_id' => $item->author_id] : ['type' => $item->type->value]);
    })->with(array_keys(EXPUNGE_FREE_TEXT_KINDS));

    it('remove o texto da :dataset excluída do titular quando o log de criação não existe', function (string $kind): void {
        [, $key] = EXPUNGE_FREE_TEXT_KINDS[$kind];
        $item = expungeFreeText($this->clinic, $this->client, $kind, EXPUNGE_FREE_TEXTS[0]);
        $item->update([$key => EXPUNGE_FREE_TEXTS[1]]);
        $item->delete();
        expungeForgetCreatedLog($item);

        Passport::actingAs($this->admin);

        $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")->assertOk();

        $logs = expungeLogsOf($item->getMorphClass(), $item->id);
        $properties = $logs->map(fn (Activity $log): string => $log->properties->toJson(JSON_UNESCAPED_UNICODE))->implode("\n");

        expect($logs->pluck('event')->all())->toBe(['updated', 'deleted'])
            ->and($properties)->not->toContain(EXPUNGE_FREE_TEXTS[0])
            ->and($properties)->not->toContain(EXPUNGE_FREE_TEXTS[1])
            ->and($logs->firstWhere('event', 'deleted')->properties['old']['client_id'])->toBe($this->client->id);
    })->with(array_keys(EXPUNGE_FREE_TEXT_KINDS));

    it('mantém idêntico o log do prontuário do titular, com notas, observações e produtos aplicados', function (): void {
        $record = ClinicalRecord::factory()->create([
            'clinic_id' => $this->clinic->id,
            'client_id' => $this->client->id,
            'professional_id' => User::factory()->create(['clinic_id' => $this->clinic->id])->id,
            'notes' => EXPUNGE_FREE_TEXTS[0],
        ]);
        $record->update(['notes' => EXPUNGE_FREE_TEXTS[1], 'skin_observations' => ['Marcela com melasma'], 'applied_products' => ['Peeling Quintino']]);
        $before = expungeRawRows([$record->id]);

        Passport::actingAs($this->admin);

        $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")->assertOk();

        expect(array_column($before, 'event'))->toBe(['created', 'updated'])
            ->and(expungeRawRows([$record->id]))->toBe($before);
    });
});

describe('expurgo dos pedidos de vínculo do portal do titular', function (): void {
    it('remove o nome, o e-mail e o telefone informados no portal dos logs de criação, decisão e exclusão dos pedidos do titular, mantendo ficha e situação', function (): void {
        $pedido = PortalLinkRequest::factory()->create([
            'clinic_id' => $this->clinic->id,
            'client_id' => $this->client->id,
            'name' => 'Marcela Quintino do Portal',
            'email' => 'marcela.portal@exemplo.com',
            'phone' => '(11) 97777-6666',
        ]);
        $pedido->update(['status' => PortalLinkRequestStatus::Rejected, 'decided_by' => $this->admin->id, 'decided_at' => now()]);

        expect(expungeLogsOf($pedido->getMorphClass(), $pedido->id)->firstWhere('event', 'created')->properties->toJson())->toContain('marcela.portal@exemplo.com');

        Passport::actingAs($this->admin);

        $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")->assertOk();

        $logs = expungeLogsOf($pedido->getMorphClass(), $pedido->id);
        $properties = $logs->map(fn (Activity $log): string => $log->properties->toJson(JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))->implode("\n");

        expect($logs->pluck('event')->all())->toBe(['created', 'updated', 'deleted'])
            ->and($properties)->not->toContain('Marcela Quintino do Portal')
            ->and($properties)->not->toContain('marcela.portal@exemplo.com')
            ->and($properties)->not->toContain('(11) 97777-6666')
            ->and($logs->firstWhere('event', 'deleted')->properties['old'])->toMatchArray(['client_id' => $this->client->id, 'status' => PortalLinkRequestStatus::Rejected->value]);
    });
});
