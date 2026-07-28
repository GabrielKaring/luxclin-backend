<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/*
 * A coluna appointments.status é protegida pela CHECK constraint
 * appointments_status_check. Estes testes amarram o enum ao contrato do banco:
 * nem um valor a mais, nem um a menos.
 */

it('persiste todos os estados do enum sem violar a CHECK constraint do banco', function (): void {
    foreach (AppointmentStatus::cases() as $status) {
        Appointment::factory()->create(['status' => $status]);
    }

    foreach (AppointmentStatus::values() as $value) {
        $this->assertDatabaseHas('appointments', ['status' => $value]);
    }
});

it('recusa no banco um status fora do enum', function (): void {
    $appointment = Appointment::factory()->create(['status' => AppointmentStatus::Pending]);

    expect(fn () => DB::table('appointments')
        ->where('id', $appointment->id)
        ->update(['status' => 'archived']))
        ->toThrow(QueryException::class, 'appointments_status_check');
});
