<?php

declare(strict_types=1);

use App\Enums\ClinicalRecordStatus;
use App\Models\ClientDocument;
use App\Models\ClientNote;
use App\Models\Clinic;
use App\Models\ClinicalRecord;
use App\Models\User;
use App\Services\Client\ClientDocumentService;
use App\Services\Client\ClientNoteService;
use App\Services\Clinical\ClinicalRecordService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->useRealRoleProvisioning();
});

const DECISION_ROLES = ['owner', 'admin', 'professional', 'receptionist', 'client'];

it('decide pela permissão do papel na clínica: os defaults dão o acesso de hoje e revogar a permissão do papel tira o acesso', function (string $permission, array $rolesWithAccess, string $revokedFrom, Closure $decides): void {
    $clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $members = [];

    foreach (DECISION_ROLES as $role) {
        $member = User::factory()->create(['clinic_id' => $clinic->id]);
        $member->assignRole($role);
        $members[$role] = $member->fresh();
    }

    $byDefault = array_keys(array_filter($members, fn (User $member): bool => $decides($member)));

    Role::query()->where('clinic_id', $clinic->id)->where('name', $revokedFrom)->sole()->revokePermissionTo($permission);

    expect($byDefault)->toBe($rolesWithAccess)
        ->and($decides($members[$revokedFrom]->fresh()))->toBeFalse();
})->with([
    'identidade completa do paciente' => [
        'patients.view-identity',
        ['owner', 'admin', 'receptionist'],
        'receptionist',
        fn (User $actor): bool => $actor->seesFullPatientIdentity(),
    ],
    'escrita no prontuário de outro profissional' => [
        'medical-records.full-access',
        ['owner', 'admin'],
        'admin',
        fn (User $actor): bool => app(ClinicalRecordService::class)->canAddPhotos(
            $actor,
            new ClinicalRecord(['clinic_id' => $actor->clinic_id, 'professional_id' => (string) Str::uuid(), 'status' => ClinicalRecordStatus::Draft]),
        ),
    ],
    'correção de anotação de outro autor' => [
        'medical-records.full-access',
        ['owner', 'admin'],
        'admin',
        fn (User $actor): bool => app(ClientNoteService::class)->canEdit(
            $actor,
            new ClientNote(['author_id' => (string) Str::uuid()]),
        ),
    ],
    'exclusão de documento de outro autor' => [
        'medical-records.full-access',
        ['owner', 'admin'],
        'admin',
        fn (User $actor): bool => app(ClientDocumentService::class)->canDelete(
            $actor,
            new ClientDocument(['uploaded_by' => (string) Str::uuid()]),
        ),
    ],
]);
