<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

function dropPulseTablesMigration(): Migration
{
    return require database_path('migrations/2026_09_10_000001_drop_pulse_tables.php');
}

it('reaplicar a migration de drop não falha quando as tabelas já foram removidas', function (): void {
    dropPulseTablesMigration()->up();

    expect(Schema::hasTable('pulse_aggregates'))->toBeFalse()
        ->and(Schema::hasTable('pulse_entries'))->toBeFalse()
        ->and(Schema::hasTable('pulse_values'))->toBeFalse();
});
