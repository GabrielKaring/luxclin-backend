<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Endereços que o provedor devolveu, e que por isso não recebem mais
     * despacho.
     */
    public function up(): void
    {
        Schema::create('undeliverable_addresses', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('address')->unique();
            $table->enum('classification', ['permanent', 'transient', 'undetermined']);
            $table->timestamp('blocked_until')->nullable();
            $table->timestamp('reported_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('undeliverable_addresses');
    }
};
