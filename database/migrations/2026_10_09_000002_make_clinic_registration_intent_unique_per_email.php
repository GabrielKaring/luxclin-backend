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
        DB::statement(<<<'SQL'
            DELETE FROM clinic_registration_intents AS older
            USING clinic_registration_intents AS newer
            WHERE older.email = newer.email
              AND (older.created_at, older.id) < (newer.created_at, newer.id)
        SQL);

        Schema::table('clinic_registration_intents', function (Blueprint $table): void {
            $table->dropIndex(['email']);
            $table->unique('email');
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('clinic_registration_intents', function (Blueprint $table): void {
            $table->dropIndex(['expires_at']);
            $table->dropUnique(['email']);
            $table->index('email');
        });
    }
};
