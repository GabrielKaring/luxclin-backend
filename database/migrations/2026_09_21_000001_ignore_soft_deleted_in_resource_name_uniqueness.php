<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['rooms', 'equipment'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $blueprint) use ($table): void {
                $blueprint->dropUnique($table.'_clinic_id_name_unique');
            });

            DB::statement(
                "CREATE UNIQUE INDEX {$table}_clinic_id_name_unique ON {$table} (clinic_id, name) WHERE deleted_at IS NULL"
            );
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            DB::statement("DROP INDEX {$table}_clinic_id_name_unique");

            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->unique(['clinic_id', 'name']);
            });
        }
    }
};
