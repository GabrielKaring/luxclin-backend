<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clinic_subscriptions', function (Blueprint $table): void {
            $table->uuid('canceled_by_user_id')->nullable();
            $table->string('cancellation_reason', 32)->nullable();
            $table->string('cancellation_comment', 1000)->nullable();
            $table->string('gateway_cancel_reason', 100)->nullable();

            $table->foreign('canceled_by_user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('clinic_subscriptions', function (Blueprint $table): void {
            $table->dropForeign(['canceled_by_user_id']);
            $table->dropColumn(['canceled_by_user_id', 'cancellation_reason', 'cancellation_comment', 'gateway_cancel_reason']);
        });
    }
};
