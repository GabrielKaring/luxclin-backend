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
        Schema::create('billing_checkouts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('clinic_id')->index();
            $table->uuid('billing_price_id');
            $table->string('plan', 32);
            $table->string('interval', 16);
            $table->string('purpose', 32);
            $table->string('status', 16);
            $table->unsignedInteger('amount_cents');
            $table->string('gateway_checkout_id', 100)->unique();
            $table->string('gateway_customer_id', 100);
            $table->string('url', 2048);
            $table->timestamp('discarded_at')->nullable();
            $table->timestamps();

            $table->foreign('clinic_id')->references('id')->on('clinics')->cascadeOnDelete();
            $table->foreign('billing_price_id')->references('id')->on('billing_prices')->restrictOnDelete();
        });

        DB::statement(
            "CREATE UNIQUE INDEX billing_checkouts_one_pending_per_clinic ON billing_checkouts (clinic_id) WHERE status = 'pending'"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_checkouts');
    }
};
