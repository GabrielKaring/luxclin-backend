<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('procedures', function (Blueprint $table): void {
            $table->boolean('room_required')->default(false)->after('available_online');
        });

        Schema::create('procedure_equipment', function (Blueprint $table): void {
            $table->uuid('procedure_id');
            $table->uuid('equipment_id');

            $table->primary(['procedure_id', 'equipment_id']);

            $table->foreign('procedure_id')->references('id')->on('procedures')->cascadeOnDelete();
            $table->foreign('equipment_id')->references('id')->on('equipment')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('procedure_equipment');

        Schema::table('procedures', function (Blueprint $table): void {
            $table->dropColumn('room_required');
        });
    }
};
