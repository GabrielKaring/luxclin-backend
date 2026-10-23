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
use App\Models\Commission;
use App\Models\Procedure;
use App\Models\User;
use App\Services\Clinical\ClinicalRecordService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

uses(RefreshDatabase::class);

function isolationMember(Clinic $clinic, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

function foreignRecordWrittenBy(object $ctx, User $professional, bool $finalized = false): ClinicalRecord
{
    $procedure = Procedure::factory()->create([
        'clinic_id' => $ctx->foreignClinic->id,
        'price' => 500.00,
        'commission_type' => 'percentage',
        'commission_value' => 10.00,
    ]);

    $startsAt = CarbonImmutable::parse('2026-01-05 08:00:00');

    $appointment = Appointment::factory()->create([
        'clinic_id' => $ctx->foreignClinic->id,
        'client_id' => $ctx->foreignClient->id,
        'professional_id' => $professional->id,
        'procedure_id' => $procedure->id,
        'status' => AppointmentStatus::InProgress,
        'price' => 500.00,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addHour(),
    ]);

    $factory = $finalized ? ClinicalRecord::factory()->finalized() : ClinicalRecord::factory();

    $record = $factory->create([
        'clinic_id' => $ctx->foreignClinic->id,
        'appointment_id' => $appointment->id,
        'client_id' => $ctx->foreignClient->id,
        'professional_id' => $professional->id,
        'notes' => 'Evolução original',
    ]);

    return ClinicalRecord::query()->withoutGlobalScope('tenant')->findOrFail($record->id);
}

beforeEach(function (): void {
    config(['clinical.disk' => 'clinical']);
    Storage::fake('clinical');

    $this->foreignClinic = Clinic::factory()->create(['uses_commission' => true]);
    $this->foreignClient = isolationMember($this->foreignClinic, 'client');
    $foreignAuthor = isolationMember($this->foreignClinic, 'professional');

    $this->ownClinic = Clinic::factory()->create(['uses_commission' => true]);
    $admin = isolationMember($this->ownClinic, 'admin');
    $author = isolationMember($this->ownClinic, 'professional');

    $this->actors = ['admin com acesso total' => $admin, 'autor do prontuário' => $author];
    $this->authors = ['admin com acesso total' => $foreignAuthor, 'autor do prontuário' => $author];

    $this->service = app(ClinicalRecordService::class);
});

dataset('ator de outra clínica', ['admin com acesso total', 'autor do prontuário']);

describe('Escrita no prontuário de outra clínica, fora do escopo tenant', function (): void {
    it('não oferece anexar fotos', function (string $who): void {
        $actor = $this->actors[$who];

        expect($this->service->canAddPhotos($actor, foreignRecordWrittenBy($this, $this->authors[$who])))->toBeFalse();
    })->with('ator de outra clínica');

    it('não altera a evolução e responde 404', function (string $who): void {
        $actor = $this->actors[$who];
        $record = foreignRecordWrittenBy($this, $this->authors[$who]);

        expect(fn () => $this->service->update($actor, $record->id, ['notes' => 'Alterado de fora']))
            ->toThrow(NotFoundHttpException::class)
            ->and($record->fresh()->notes)->toBe('Evolução original');
    })->with('ator de outra clínica');

    it('não grava foto no banco nem no storage e responde 404', function (string $who): void {
        $actor = $this->actors[$who];
        $record = foreignRecordWrittenBy($this, $this->authors[$who]);

        expect(fn () => $this->service->attachPhotos($actor, $record, [UploadedFile::fake()->image('antes.jpg')], ClinicalRecordPhotoType::Before))
            ->toThrow(NotFoundHttpException::class)
            ->and(Storage::disk('clinical')->allFiles())->toBe([])
            ->and(ClinicalRecordPhoto::query()->withoutGlobalScopes()->count())->toBe(0);
    })->with('ator de outra clínica');

    it('não finaliza, não conclui o atendimento nem gera comissão e responde 404', function (string $who): void {
        $actor = $this->actors[$who];
        $record = foreignRecordWrittenBy($this, $this->authors[$who]);

        expect(fn () => $this->service->finalize($actor, $record->id))
            ->toThrow(NotFoundHttpException::class)
            ->and(Commission::query()->withoutGlobalScopes()->count())->toBe(0)
            ->and($record->fresh()->status)->toBe(ClinicalRecordStatus::Draft)
            ->and(Appointment::query()->withoutGlobalScopes()->findOrFail($record->appointment_id)->status)
            ->toBe(AppointmentStatus::InProgress);
    })->with('ator de outra clínica');

    it('não registra adendo e responde 404', function (string $who): void {
        $actor = $this->actors[$who];
        $record = foreignRecordWrittenBy($this, $this->authors[$who], finalized: true);

        expect(fn () => $this->service->addAddendum($actor, $record->id, 'Adendo de fora'))
            ->toThrow(NotFoundHttpException::class)
            ->and(ClinicalRecordAddendum::query()->withoutGlobalScopes()->count())->toBe(0);
    })->with('ator de outra clínica');
});
