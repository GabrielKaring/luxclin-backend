<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

const FINANCIAL_REPORTS_INDEX = 'appointments_clinic_status_starts_at_index';

function financialReportsIndexMigration(): Migration
{
    return require database_path('migrations/2026_08_17_000003_add_financial_reports_index_to_appointments_table.php');
}

it('cria o índice dos relatórios financeiros em appointments', function (): void {
    expect(Schema::hasIndex('appointments', FINANCIAL_REPORTS_INDEX))->toBeTrue();
});

it('remove e recria o índice ao reverter e reaplicar a migration', function (): void {
    $migration = financialReportsIndexMigration();

    $migration->down();

    expect(Schema::hasIndex('appointments', FINANCIAL_REPORTS_INDEX))->toBeFalse();

    $migration->up();

    expect(Schema::hasIndex('appointments', FINANCIAL_REPORTS_INDEX))->toBeTrue();
});
