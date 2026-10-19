<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_payments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('clinic_id');
            $table->uuid('clinic_subscription_id');
            $table->uuid('billing_checkout_id')->nullable();
            $table->string('gateway_checkout_id', 100)->unique();
            $table->string('gateway_payment_id', 100)->nullable();
            $table->unsignedInteger('amount_cents');
            $table->string('method', 16)->nullable();
            $table->string('receipt_url', 2048)->nullable();
            $table->timestamp('paid_at');
            $table->timestamps();

            $table->index(['clinic_id', 'paid_at']);

            $table->foreign('clinic_id')->references('id')->on('clinics')->restrictOnDelete();
            $table->foreign('clinic_subscription_id')->references('id')->on('clinic_subscriptions')->restrictOnDelete();
            $table->foreign('billing_checkout_id')->references('id')->on('billing_checkouts')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_payments');
    }
};
