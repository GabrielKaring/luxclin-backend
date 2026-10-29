<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COLUMNS = ['notify_appointment_reminder', 'notify_appointment_confirmation'];

    public function up(): void
    {
        $this->setDefault(false);

        DB::table('clinics')->update(array_fill_keys(self::COLUMNS, false));
    }

    public function down(): void
    {
        $this->setDefault(true);
    }

    private function setDefault(bool $value): void
    {
        Schema::table('clinics', function (Blueprint $table) use ($value): void {
            foreach (self::COLUMNS as $column) {
                $table->boolean($column)->default($value)->change();
            }
        });
    }
};
