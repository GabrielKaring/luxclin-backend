<?php

declare(strict_types=1);

use App\Enums\DataSubjectRequestStatus;
use App\Models\ClientDocument;
use App\Models\Clinic;
use App\Models\ClinicalRecord;
use App\Models\ClinicalRecordPhoto;
use App\Models\DataSubjectRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const CLINIC_ORIGIN_NOTES = [
    'pending' => 'Marcela Quintino ligou pedindo exclusão, diz que mudou de cidade',
    'completed' => 'Marcela Quintino pediu cópia dos dados no balcão, acompanhada do marido',
    'other' => 'Joana Vizinha pediu exclusão pelo WhatsApp',
];

function clinicOriginPatient(Clinic $clinic): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);
    $patient = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $patient->assignRole('client');

    return $patient;
}

function clinicOriginRequest(Clinic $clinic, User $patient, User $registrar, string $notes, bool $deletion = true, bool $completed = false): DataSubjectRequest
{
    $factory = DataSubjectRequest::factory()->registeredByClinic($registrar);
    $factory = $deletion ? $factory->deletion() : $factory;
    $factory = $completed ? $factory->completed() : $factory;

    return $factory->create(['clinic_id' => $clinic->id, 'client_id' => $patient->id, 'notes' => $notes]);
}

function clinicOriginLogsJson(DataSubjectRequest $request): string
{
    return Activity::query()
        ->where('subject_type', $request->getMorphClass())
        ->where('subject_id', $request->id)
        ->orderBy('id')
        ->get()
        ->map(fn (Activity $log): string => $log->properties->toJson(JSON_UNESCAPED_UNICODE))
        ->implode("\n");
}

beforeEach(function (): void {
    Storage::fake(config('clinical.disk'));

    $this->clinic = Clinic::factory()->create();
    $this->patient = clinicOriginPatient($this->clinic);
    $this->admin = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->admin->assignRole('admin');
});

describe('execução da solicitação registrada pela clínica', function (): void {
    it('POST export conclui a solicitação de exportação registrada pela clínica e devolve os dados do titular', function (): void {
        $request = clinicOriginRequest($this->clinic, $this->patient, $this->admin, CLINIC_ORIGIN_NOTES['pending'], deletion: false);

        Passport::actingAs($this->admin);

        $this->postJson("/api/v1/privacy/requests/{$request->id}/export")
            ->assertOk()
            ->assertJsonPath('data.client.id', $this->patient->id);

        $this->assertDatabaseHas('data_subject_requests', [
            'id' => $request->id,
            'status' => DataSubjectRequestStatus::Completed->value,
            'executed_by' => $this->admin->id,
            'origin' => 'clinic',
        ]);
    });

    it('POST anonymize conclui a solicitação de exclusão registrada pela clínica e apaga fotos e documentos do titular do disco clínico', function (): void {
        $disk = config('clinical.disk');
        $request = clinicOriginRequest($this->clinic, $this->patient, $this->admin, CLINIC_ORIGIN_NOTES['pending']);
        $record = ClinicalRecord::factory()->create([
            'clinic_id' => $this->clinic->id,
            'client_id' => $this->patient->id,
            'professional_id' => $this->admin->id,
        ]);
        $photo = ClinicalRecordPhoto::factory()->create(['clinic_id' => $this->clinic->id, 'clinical_record_id' => $record->id, 'disk' => $disk]);
        $document = ClientDocument::factory()->create(['clinic_id' => $this->clinic->id, 'client_id' => $this->patient->id]);
        $files = [$photo->path, $photo->thumbnail_path, $document->path];
        foreach ($files as $file) {
            Storage::disk($disk)->put($file, 'conteudo');
        }

        Passport::actingAs($this->admin);

        $this->postJson("/api/v1/privacy/requests/{$request->id}/anonymize")
            ->assertOk()
            ->assertJsonPath('data.status', DataSubjectRequestStatus::Completed->value);

        $this->assertDatabaseMissing('clinical_record_photos', ['id' => $photo->id]);
        $this->assertDatabaseMissing('client_documents', ['id' => $document->id]);
        Storage::disk($disk)->assertMissing($files);
    });
});

describe('observação da solicitação na anonimização', function (): void {
    beforeEach(function (): void {
        $this->previous = clinicOriginRequest($this->clinic, $this->patient, $this->admin, CLINIC_ORIGIN_NOTES['completed'], deletion: false, completed: true);
        $this->request = clinicOriginRequest($this->clinic, $this->patient, $this->admin, CLINIC_ORIGIN_NOTES['pending']);
        $this->other = clinicOriginRequest($this->clinic, clinicOriginPatient($this->clinic), $this->admin, CLINIC_ORIGIN_NOTES['other']);
    });

    it('anula a observação de todas as solicitações do titular, inclusive a já concluída, e responde sem ela mantendo origem e canal', function (): void {
        Passport::actingAs($this->admin);

        $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")
            ->assertOk()
            ->assertJsonPath('data.notes', null)
            ->assertJsonPath('data.origin', 'clinic')
            ->assertJsonPath('data.channel', 'phone');

        expect($this->request->fresh()->notes)->toBeNull()
            ->and($this->previous->fresh()->notes)->toBeNull()
            ->and($this->previous->fresh()->status)->toBe(DataSubjectRequestStatus::Completed)
            ->and($this->other->fresh()->notes)->toBe(CLINIC_ORIGIN_NOTES['other']);
    });

    it('remove a observação antiga de todos os logs das solicitações do titular, inclusive do log da própria anulação, sem tocar o log de outro paciente', function (): void {
        Passport::actingAs($this->admin);

        $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")->assertOk();

        $previousLogs = Activity::query()->where('subject_id', $this->previous->id)->orderBy('id')->pluck('event')->all();

        expect($previousLogs)->toBe(['created', 'updated'])
            ->and(clinicOriginLogsJson($this->previous))->not->toContain(CLINIC_ORIGIN_NOTES['completed'])
            ->and(clinicOriginLogsJson($this->request))->not->toContain(CLINIC_ORIGIN_NOTES['pending'])
            ->and(clinicOriginLogsJson($this->other))->toContain(CLINIC_ORIGIN_NOTES['other']);
    });
});
