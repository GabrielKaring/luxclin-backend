<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_prices', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('plan', 32);
            $table->string('interval', 16);
            $table->unsignedInteger('amount_cents');
            $table->boolean('founder')->default(false);
            $table->string('external_id', 100)->unique();
            $table->string('gateway_product_id', 100)->nullable()->unique();
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->index(['plan', 'interval', 'founder', 'active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_prices');
    }
};
