<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clinics', function (Blueprint $table): void {
            $table->timestamp('financial_module_since')->nullable();
        });

        DB::table('clinics')
            ->whereNot(fn (Builder $query) => $query
                ->whereIn('access_status', ['trial', 'trial_expired'])
                ->orWhereExists(fn (Builder $subscriptions) => $subscriptions
                    ->select(DB::raw(1))
                    ->from('clinic_subscriptions')
                    ->whereColumn('clinic_subscriptions.clinic_id', 'clinics.id')
                    ->where('clinic_subscriptions.status', 'active')
                    ->whereIn('clinic_subscriptions.plan', ['profissional', 'premium'])))
            ->update(['financial_module_since' => now()]);
    }

    public function down(): void
    {
        Schema::table('clinics', function (Blueprint $table): void {
            $table->dropColumn('financial_module_since');
        });
    }
};
