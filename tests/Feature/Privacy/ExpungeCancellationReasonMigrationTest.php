<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

const LEAKED_CANCELLATION_REASON = 'Titular em tratamento psiquiátrico';

function expungeCancellationReasonMigration(): Migration
{
    return require database_path('migrations/2026_10_02_000001_expunge_cancellation_reason_from_activity_log_of_anonymized_subjects.php');
}

function cancelledAppointmentOfNewClient(): Appointment
{
    $clinic = Clinic::factory()->create();
    $appointment = Appointment::factory()->create([
        'clinic_id' => $clinic->id,
        'client_id' => User::factory()->create(['clinic_id' => $clinic->id])->id,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $clinic->id])->id,
    ]);
    $appointment->update(['status' => AppointmentStatus::Cancelled, 'cancelled_at' => now(), 'cancellation_reason' => LEAKED_CANCELLATION_REASON]);

    return $appointment;
}

function appointmentLogRows(array $appointmentIds): array
{
    return DB::table('activity_log')->whereIn('subject_id', $appointmentIds)->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all();
}

describe('migration de expurgo do motivo de cancelamento dos titulares já anonimizados', function (): void {
    it('remove o motivo de cancelamento dos agendamentos de todo titular anonimizado, inclusive o removido, e uma segunda execução não altera nenhuma linha', function (): void {
        $active = cancelledAppointmentOfNewClient();
        $removed = cancelledAppointmentOfNewClient();

        foreach ([$active, $removed] as $appointment) {
            $appointment->client->forceFill(['anonymized_at' => now()])->save();
        }
        $removed->client->delete();

        expungeCancellationReasonMigration()->up();

        $firstRun = appointmentLogRows([$active->id, $removed->id]);
        $updated = array_map(fn (array $row): array => json_decode($row['properties'], true), array_filter($firstRun, fn (array $row): bool => $row['event'] === 'updated'));

        expect($updated)->toHaveCount(2);

        foreach ($updated as $properties) {
            expect($properties['old'])->not->toHaveKey('cancellation_reason')
                ->and($properties['attributes'])->not->toHaveKey('cancellation_reason')
                ->and($properties['attributes'])->toMatchArray(['status' => AppointmentStatus::Cancelled->value]);
        }

        $this->travel(1)->hour();

        expungeCancellationReasonMigration()->up();

        expect(appointmentLogRows([$active->id, $removed->id]))->toBe($firstRun);
    });

    it('não altera nenhum log de agendamento quando nenhum titular foi anonimizado', function (): void {
        $appointment = cancelledAppointmentOfNewClient();
        $before = appointmentLogRows([$appointment->id]);

        expungeCancellationReasonMigration()->up();

        expect(array_column(array_map(fn (array $row): array => json_decode($row['properties'], true)['attributes'], $before), 'cancellation_reason'))->toContain(LEAKED_CANCELLATION_REASON)
            ->and(appointmentLogRows([$appointment->id]))->toBe($before);
    });
});
