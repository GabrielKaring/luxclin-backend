<?php

declare(strict_types=1);

use App\Enums\ClinicRole;
use App\Enums\PermissionName;
use App\Models\Clinic;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\TruncatesDatabase;

uses(TruncatesDatabase::class);

function truncationHarnessTablesWithRows(): array
{
    $tables = array_column(DB::select(
        "select table_name from information_schema.tables
         where table_schema = current_schema() and table_type = 'BASE TABLE' and table_name <> 'migrations'
         order by table_name",
    ), 'table_name');

    return array_values(array_filter($tables, fn (string $table): bool => DB::table($table)->exists()));
}

it('devolve o banco à semente ao sair, desfazendo o que o teste gravou nos papéis globais e da clínica', function (): void {
    $clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);
    User::factory()->create(['clinic_id' => $clinic->id])->assignRole(ClinicRole::Admin->value);
    Role::findByName(ClinicRole::Admin->value, 'api')->revokePermissionTo(PermissionName::UsersManage->value);

    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
    Role::query()->whereNull('clinic_id')->where('name', 'client')->sole()
        ->syncPermissions([PermissionName::UsersManage->value]);
    Permission::create(['name' => 'extra.criada-pelo-teste', 'guard_name' => 'api']);

    expect(truncationHarnessTablesWithRows())->toContain('clinics', 'users', 'model_has_roles');

    $this->tearDownTruncatesDatabase();

    expect(truncationHarnessTablesWithRows())->toBe(['permissions', 'role_has_permissions', 'roles'])
        ->and(DB::table('permissions')->pluck('name')->all())
        ->toEqualCanonicalizing(array_column(PermissionName::cases(), 'value'))
        ->and(DB::table('roles')->get(['name', 'clinic_id'])->map(fn (object $role): array => (array) $role)->all())
        ->toBe([['name' => 'client', 'clinic_id' => null]])
        ->and(Role::query()->whereNull('clinic_id')->sole()->permissions->pluck('name')->all())
        ->toBe([PermissionName::PatientsViewOwnPortal->value]);
});

it('desfaz a transação que o teste deixou aberta antes de limpar, para a limpeza não morrer com a conexão', function (): void {
    DB::beginTransaction();
    Clinic::factory()->create();

    $this->tearDownTruncatesDatabase();

    expect(DB::transactionLevel())->toBe(0)
        ->and(truncationHarnessTablesWithRows())->toBe(['permissions', 'role_has_permissions', 'roles']);
});
