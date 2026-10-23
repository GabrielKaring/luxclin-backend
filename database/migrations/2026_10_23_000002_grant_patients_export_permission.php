<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const PERMISSION = 'patients.export';

    private const GUARD = 'api';

    private const GRANTED_ROLES = ['owner', 'admin'];

    public function up(): void
    {
        $now = now();

        DB::table('permissions')->insertOrIgnore([
            'name' => self::PERMISSION,
            'guard_name' => self::GUARD,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $permissionId = DB::table('permissions')
            ->where('name', self::PERMISSION)
            ->where('guard_name', self::GUARD)
            ->value('id');

        $grants = DB::table('roles')
            ->whereNotNull('clinic_id')
            ->where('guard_name', self::GUARD)
            ->whereIn('name', self::GRANTED_ROLES)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (int $roleId): array => ['permission_id' => $permissionId, 'role_id' => $roleId])
            ->all();

        DB::table('role_has_permissions')->insertOrIgnore($grants);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        DB::table('permissions')
            ->where('name', self::PERMISSION)
            ->where('guard_name', self::GUARD)
            ->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
