<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        DB::table('clinics')
            ->where('access_status', 'active')
            ->whereNull('deleted_at')
            ->whereNotExists(fn ($query) => $query
                ->select(DB::raw(1))
                ->from('clinic_subscriptions')
                ->whereColumn('clinic_subscriptions.clinic_id', 'clinics.id')
                ->where('clinic_subscriptions.status', 'active'))
            ->orderBy('id')
            ->pluck('id')
            ->each(fn (string $clinicId) => DB::table('clinic_subscriptions')->insert([
                'id' => (string) Str::uuid7(),
                'clinic_id' => $clinicId,
                'plan' => 'premium',
                'interval' => null,
                'source' => 'legacy',
                'status' => 'active',
                'current_period_start' => $now,
                'current_period_end' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]));
    }

    public function down(): void
    {
        DB::table('clinic_subscriptions')->where('source', 'legacy')->delete();
    }
};
