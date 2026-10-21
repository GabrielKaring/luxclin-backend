<?php

declare(strict_types=1);

use App\Enums\ClinicRole;
use App\Models\Clinic;
use App\Models\ProfessionalProfile;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

function professionalProfileBackfill(): Migration
{
    return require database_path('migrations/2026_10_21_000001_backfill_professional_profiles_for_attending_users.php');
}

function backfillMemberWithRoleIn(Clinic $userClinic, Clinic $roleClinic, string $role, array $attributes = []): User
{
    $user = User::factory()->create([...$attributes, 'clinic_id' => $userClinic->id]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($roleClinic->id);
    $user->assignRole($role);

    return $user;
}

function backfillMember(Clinic $clinic, string $role, array $attributes = []): User
{
    return backfillMemberWithRoleIn($clinic, $clinic, $role, $attributes);
}

function profileRowsOf(User $user): array
{
    return DB::table('professional_profiles')
        ->where('user_id', $user->id)
        ->get(['clinic_id', 'job_title', 'council_registration'])
        ->map(fn (object $row): array => (array) $row)
        ->all();
}

it('cria perfil sem função nem registro para o profissional e o owner da clínica, inclusive inativo, e para mais ninguém', function (): void {
    $clinic = Clinic::factory()->create();
    $professional = backfillMember($clinic, ClinicRole::Professional->value);
    $owner = backfillMember($clinic, ClinicRole::Owner->value);
    $inactive = backfillMember($clinic, ClinicRole::Professional->value, ['is_active' => false]);
    $removed = backfillMember($clinic, ClinicRole::Professional->value);
    $removed->delete();
    $others = [
        backfillMember($clinic, ClinicRole::Receptionist->value),
        backfillMember($clinic, ClinicRole::Admin->value),
        backfillMember($clinic, 'client'),
    ];

    professionalProfileBackfill()->up();

    $blank = [['clinic_id' => $clinic->id, 'job_title' => null, 'council_registration' => null]];

    expect(profileRowsOf($professional))->toBe($blank)
        ->and(profileRowsOf($owner))->toBe($blank)
        ->and(profileRowsOf($inactive))->toBe($blank)
        ->and(profileRowsOf($removed))->toBe([]);

    foreach ($others as $other) {
        expect(profileRowsOf($other))->toBe([]);
    }
});

it('não conta o papel de quem atende atribuído em outra clínica que não a do usuário', function (): void {
    $clinic = Clinic::factory()->create();
    $otherClinic = Clinic::factory()->create();
    $roleElsewhere = backfillMemberWithRoleIn($clinic, $otherClinic, ClinicRole::Professional->value);

    professionalProfileBackfill()->up();

    expect(profileRowsOf($roleElsewhere))->toBe([]);
});

it('roda de novo sem duplicar nem alterar o perfil que já existia', function (): void {
    $clinic = Clinic::factory()->create();
    $withProfile = backfillMember($clinic, ClinicRole::Professional->value);
    ProfessionalProfile::factory()->create([
        'user_id' => $withProfile->id,
        'clinic_id' => $clinic->id,
        'job_title' => 'Biomédica esteta',
        'council_registration' => 'CRBM 12345',
    ]);
    $withoutProfile = backfillMember($clinic, ClinicRole::Professional->value);

    professionalProfileBackfill()->up();
    professionalProfileBackfill()->up();

    expect(profileRowsOf($withProfile))->toBe([['clinic_id' => $clinic->id, 'job_title' => 'Biomédica esteta', 'council_registration' => 'CRBM 12345']])
        ->and(profileRowsOf($withoutProfile))->toHaveCount(1);
});
