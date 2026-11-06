<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mail_daily_usage', function (Blueprint $table): void {
            $table->date('day')->primary();
            $table->unsignedInteger('sent')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_daily_usage');
    }
};
