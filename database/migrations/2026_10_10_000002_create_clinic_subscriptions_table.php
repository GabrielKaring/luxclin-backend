<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clinic_subscriptions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('clinic_id')->index();
            $table->string('plan', 32);
            $table->string('interval', 16)->nullable();
            $table->string('source', 16);
            $table->string('status', 16);
            $table->uuid('billing_price_id')->nullable();
            $table->unsignedInteger('amount_cents')->nullable();
            $table->timestamp('current_period_start')->nullable();
            $table->timestamp('current_period_end')->nullable();
            $table->string('scheduled_plan', 32)->nullable();
            $table->string('scheduled_interval', 16)->nullable();
            $table->timestamp('scheduled_change_at')->nullable();
            $table->timestamp('canceled_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->string('gateway_subscription_id', 100)->nullable()->unique();
            $table->string('gateway_customer_id', 100)->nullable();
            $table->timestamps();

            $table->foreign('clinic_id')->references('id')->on('clinics')->restrictOnDelete();
            $table->foreign('billing_price_id')->references('id')->on('billing_prices')->restrictOnDelete();
        });

        DB::statement(
            "CREATE UNIQUE INDEX clinic_subscriptions_one_active_per_clinic ON clinic_subscriptions (clinic_id) WHERE status = 'active'"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_subscriptions');
    }
};
