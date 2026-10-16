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
        Schema::table('billing_checkouts', function (Blueprint $table): void {
            $table->uuid('clinic_subscription_id')->nullable();
            $table->string('gateway_product_id', 100)->nullable();
            $table->timestamp('subscription_period_end')->nullable();

            $table->foreign('clinic_subscription_id')->references('id')->on('clinic_subscriptions')->restrictOnDelete();
        });

        Schema::table('clinic_subscriptions', function (Blueprint $table): void {
            $table->uuid('gateway_plan_change_price_id')->nullable();
            $table->string('gateway_plan_change_id', 100)->nullable();
            $table->timestamp('gateway_anchored_at')->nullable();

            $table->foreign('gateway_plan_change_price_id')->references('id')->on('billing_prices')->restrictOnDelete();
        });

        Schema::create('billing_refused_renewals', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('clinic_id');
            $table->uuid('clinic_subscription_id');
            $table->string('gateway_checkout_id', 100)->unique();
            $table->timestamps();

            $table->index('clinic_subscription_id');

            $table->foreign('clinic_id')->references('id')->on('clinics')->restrictOnDelete();
            $table->foreign('clinic_subscription_id')->references('id')->on('clinic_subscriptions')->restrictOnDelete();
        });

        DB::table('clinic_subscriptions')
            ->where('source', 'gateway')
            ->update(['gateway_anchored_at' => DB::raw('COALESCE((SELECT MIN(billing_payments.paid_at) FROM billing_payments WHERE billing_payments.clinic_subscription_id = clinic_subscriptions.id AND billing_payments.billing_checkout_id IS NOT NULL), clinic_subscriptions.created_at)')]);
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_refused_renewals');

        Schema::table('clinic_subscriptions', function (Blueprint $table): void {
            $table->dropForeign(['gateway_plan_change_price_id']);
            $table->dropColumn(['gateway_plan_change_price_id', 'gateway_plan_change_id', 'gateway_anchored_at']);
        });

        Schema::table('billing_checkouts', function (Blueprint $table): void {
            $table->dropForeign(['clinic_subscription_id']);
            $table->dropColumn(['clinic_subscription_id', 'gateway_product_id', 'subscription_period_end']);
        });
    }
};
