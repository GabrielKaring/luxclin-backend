<?php

declare(strict_types=1);

use App\Enums\ClinicRole;
use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

it('cria quem atende com o papel e o perfil na clínica informada', function (Closure $clinicArgument, ClinicRole $role): void {
    $clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId(Clinic::factory()->create()->id);

    $user = User::factory()->professional($clinicArgument($clinic), $role)->create();

    $roles = DB::table('model_has_roles')
        ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
        ->where('model_has_roles.model_uuid', $user->id)
        ->get(['roles.name', 'roles.clinic_id as role_clinic_id', 'model_has_roles.clinic_id as team_id'])
        ->map(fn (object $row): array => (array) $row)
        ->all();

    expect($user->clinic_id)->toBe($clinic->id)
        ->and($roles)->toBe([['name' => $role->value, 'role_clinic_id' => $clinic->id, 'team_id' => $clinic->id]])
        ->and(DB::table('professional_profiles')->where('user_id', $user->id)->pluck('clinic_id')->all())->toBe([$clinic->id]);
})->with([
    'profissional, pela clínica' => [fn (Clinic $clinic): Clinic => $clinic, ClinicRole::Professional],
    'owner, pelo id da clínica' => [fn (Clinic $clinic): string => $clinic->id, ClinicRole::Owner],
]);
