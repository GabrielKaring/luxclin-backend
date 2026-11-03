<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_imports', function (Blueprint $table): void {
            $table->unsignedInteger('analysis_generation')->default(1)->after('processed_rows');
        });
    }

    public function down(): void
    {
        Schema::table('client_imports', function (Blueprint $table): void {
            $table->dropColumn('analysis_generation');
        });
    }
};
