<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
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

        // Quem já tem o módulo financeiro (teste, legado Premium, assinatura Profissional ou Premium) o tem
        // desde antes do primeiro atendimento gravado: nenhuma comissão que nasceria hoje deixa de nascer.
        DB::table('clinics')
            ->where(fn (Builder $query) => $query
                ->whereIn('access_status', ['trial', 'trial_expired'])
                ->orWhereExists(fn (Builder $subscriptions) => $subscriptions
                    ->select(DB::raw(1))
                    ->from('clinic_subscriptions')
                    ->whereColumn('clinic_subscriptions.clinic_id', 'clinics.id')
                    ->where('clinic_subscriptions.status', 'active')
                    ->whereIn('clinic_subscriptions.plan', ['profissional', 'premium'])))
            ->orderBy('id')
            ->get(['id', 'created_at'])
            ->each(function (object $clinic): void {
                $firstAppointment = DB::table('appointments')->where('clinic_id', $clinic->id)->min('starts_at');
                $since = collect([$clinic->created_at, $firstAppointment])
                    ->filter()
                    ->map(fn (string $moment): CarbonImmutable => CarbonImmutable::parse($moment))
                    ->min() ?? now();

                DB::table('clinics')->where('id', $clinic->id)->update(['financial_module_since' => $since]);
            });
    }

    public function down(): void
    {
        Schema::table('clinics', function (Blueprint $table): void {
            $table->dropColumn('financial_module_since');
        });
    }
};
