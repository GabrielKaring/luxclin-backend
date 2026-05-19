<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Passport cria user_id como bigint, mas User usa HasUuids (uuid).
// Esta migration corrige as colunas afetadas.
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE oauth_access_tokens ALTER COLUMN user_id TYPE uuid USING NULL');
        DB::statement('ALTER TABLE oauth_auth_codes ALTER COLUMN user_id TYPE uuid USING NULL');
        DB::statement('ALTER TABLE oauth_device_codes ALTER COLUMN user_id TYPE uuid USING NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE oauth_access_tokens ALTER COLUMN user_id TYPE bigint USING NULL');
        DB::statement('ALTER TABLE oauth_auth_codes ALTER COLUMN user_id TYPE bigint USING NULL');
        DB::statement('ALTER TABLE oauth_device_codes ALTER COLUMN user_id TYPE bigint USING NULL');
    }
};
