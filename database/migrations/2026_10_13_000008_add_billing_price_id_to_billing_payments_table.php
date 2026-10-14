<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_payments', function (Blueprint $table): void {
            $table->uuid('billing_price_id')->nullable();

            $table->foreign('billing_price_id')->references('id')->on('billing_prices')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('billing_payments', function (Blueprint $table): void {
            $table->dropForeign(['billing_price_id']);
            $table->dropColumn('billing_price_id');
        });
    }
};
