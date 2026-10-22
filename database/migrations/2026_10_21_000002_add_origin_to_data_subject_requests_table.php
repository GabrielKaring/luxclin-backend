<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('data_subject_requests', function (Blueprint $table): void {
            $table->enum('origin', ['subject', 'clinic'])->default('subject');
            $table->uuid('registered_by')->nullable()->index();
            $table->enum('channel', ['in_person', 'phone', 'email', 'whatsapp', 'other'])->nullable();
            $table->string('notes', 500)->nullable();

            $table->foreign('registered_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('data_subject_requests', function (Blueprint $table): void {
            $table->dropForeign(['registered_by']);
            $table->dropColumn(['origin', 'registered_by', 'channel', 'notes']);
        });
    }
};
