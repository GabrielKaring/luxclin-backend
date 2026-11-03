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
            $table->unsignedInteger('import_generation')->default(0)->after('analysis_generation');
            $table->json('result')->nullable()->after('totals');
        });
    }

    public function down(): void
    {
        Schema::table('client_imports', function (Blueprint $table): void {
            $table->dropColumn(['import_generation', 'result']);
        });
    }
};
