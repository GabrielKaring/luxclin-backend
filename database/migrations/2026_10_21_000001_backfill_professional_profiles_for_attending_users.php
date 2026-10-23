<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const ATTENDING_ROLES = ['professional', 'owner'];

    public function up(): void
    {
        $now = now();

        DB::table('users')
            ->whereNotNull('users.clinic_id')
            ->whereNull('users.deleted_at')
            ->whereExists(fn (Builder $query) => $query
                ->select(DB::raw(1))
                ->from('model_has_roles')
                ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                ->whereColumn('model_has_roles.model_uuid', 'users.id')
                ->where('model_has_roles.model_type', User::class)
                ->whereColumn('model_has_roles.clinic_id', 'users.clinic_id')
                ->where(fn (Builder $scope) => $scope
                    ->whereNull('roles.clinic_id')
                    ->orWhereColumn('roles.clinic_id', 'users.clinic_id'))
                ->where('roles.guard_name', 'api')
                ->whereIn('roles.name', self::ATTENDING_ROLES))
            ->whereNotExists(fn (Builder $query) => $query
                ->select(DB::raw(1))
                ->from('professional_profiles')
                ->whereColumn('professional_profiles.user_id', 'users.id'))
            ->orderBy('users.id')
            ->get(['users.id', 'users.clinic_id'])
            ->each(fn (object $user) => DB::table('professional_profiles')->insert([
                'id' => (string) Str::uuid7(),
                'clinic_id' => $user->clinic_id,
                'user_id' => $user->id,
                'job_title' => null,
                'council_registration' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]));
    }

    /**
     * Sem volta: o perfil criado aqui não se distingue do que a clínica cadastrou depois.
     */
    public function down(): void {}
};
