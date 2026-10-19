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
        Schema::table('procedures', function (Blueprint $table): void {
            $table->unsignedSmallInteger('min_age')->nullable()->after('is_active');
            $table->unsignedSmallInteger('max_age')->nullable()->after('min_age');
        });

        DB::statement('ALTER TABLE procedures ADD CONSTRAINT procedures_age_range_check CHECK (max_age IS NULL OR (min_age IS NOT NULL AND max_age >= min_age))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE procedures DROP CONSTRAINT IF EXISTS procedures_age_range_check');

        Schema::table('procedures', function (Blueprint $table): void {
            $table->dropColumn(['min_age', 'max_age']);
        });
    }
};
