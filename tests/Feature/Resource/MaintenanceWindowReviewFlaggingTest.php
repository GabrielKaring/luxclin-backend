<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\MaintenanceWindow;
use App\Models\Room;
use App\Models\User;
use App\Services\Appointment\AppointmentReviewFlagging;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const FLAGGING_TIMEZONE = 'America/Sao_Paulo';
const FLAGGING_REASON_JUNE_20_TO_22 = 'A sala Sala 4 estará em manutenção de 20/06/2026 08:00 a 22/06/2026 18:00. Combine um novo horário com o cliente.';
const FLAGGING_REASON_JULY_01_TO_02 = 'A sala Sala 4 estará em manutenção de 01/07/2026 09:30 a 02/07/2026 17:00. Combine um novo horário com o cliente.';

function flaggingAppointment(Clinic $clinic, Room $room, string $from, string $to, AppointmentStatus $status, ?string $reviewReason = null): Appointment
{
    return Appointment::factory()->create([
        'clinic_id' => $clinic->id,
        'room_id' => $room->id,
        'starts_at' => Carbon::parse($from, FLAGGING_TIMEZONE)->utc(),
        'ends_at' => Carbon::parse($to, FLAGGING_TIMEZONE)->utc(),
        'status' => $status,
        'review_reason' => $reviewReason,
    ]);
}

function flaggingRow(Appointment $appointment): object
{
    return DB::table('appointments')->where('id', $appointment->id)->first();
}

function flaggingPostRoomWindow(string $roomId): TestResponse
{
    return test()->postJson('/api/v1/maintenance-windows', [
        'maintainable_type' => 'room',
        'maintainable_id' => $roomId,
        'starts_at' => '2026-06-20 08:00:00',
        'ends_at' => '2026-06-22 18:00:00',
        'notes' => 'Troca da lâmpada do laser.',
    ]);
}

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-06-15 10:00:00', FLAGGING_TIMEZONE)->utc());

    $this->clinic = Clinic::factory()->create(['timezone' => FLAGGING_TIMEZONE]);

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->admin = User::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->admin->assignRole('admin');

    $this->room = Room::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Sala 4']);
});

describe('Manutenção de sala sobre atendimentos em aberto', function (): void {
    it('devolve para pendente os confirmados e pendentes do período, com o motivo no fuso da clínica e a auditoria do admin', function (): void {
        $confirmado = flaggingAppointment($this->clinic, $this->room, '2026-06-20 09:00:00', '2026-06-20 10:00:00', AppointmentStatus::Confirmed);
        $pendente = flaggingAppointment($this->clinic, $this->room, '2026-06-22 17:00:00', '2026-06-22 18:00:00', AppointmentStatus::Pending);

        Passport::actingAs($this->admin);

        flaggingPostRoomWindow($this->room->id)
            ->assertCreated()
            ->assertJsonPath('data.flagged_for_review', 2)
            ->assertJsonPath('data.resource.id', $this->room->id)
            ->assertJsonPath('data.starts_at', Carbon::parse('2026-06-20 08:00:00', FLAGGING_TIMEZONE)->utc()->toISOString())
            ->assertJsonPath('data.notes', 'Troca da lâmpada do laser.');

        foreach ([$confirmado, $pendente] as $appointment) {
            $row = flaggingRow($appointment);

            expect($row->status)->toBe(AppointmentStatus::Pending->value)
                ->and($row->review_reason)->toBe(FLAGGING_REASON_JUNE_20_TO_22);

            $audit = Activity::query()
                ->where('subject_type', $appointment->getMorphClass())
                ->where('subject_id', $appointment->id)
                ->where('event', 'updated')
                ->sole();

            expect($audit->causer_id)->toBe($this->admin->id)
                ->and($audit->properties['attributes']['review_reason'])->toBe(FLAGGING_REASON_JUNE_20_TO_22);
        }
    });

    it('não mexe em atendimento que já saiu do aberto', function (AppointmentStatus $status): void {
        $appointment = flaggingAppointment($this->clinic, $this->room, '2026-06-20 09:00:00', '2026-06-20 10:00:00', $status);

        Passport::actingAs($this->admin);

        flaggingPostRoomWindow($this->room->id)
            ->assertCreated()
            ->assertJsonPath('data.flagged_for_review', 0);

        expect(flaggingRow($appointment)->status)->toBe($status->value)
            ->and(flaggingRow($appointment)->review_reason)->toBeNull();
    })->with([
        'em atendimento' => AppointmentStatus::InProgress,
        'concluído' => AppointmentStatus::Completed,
        'cancelado' => AppointmentStatus::Cancelled,
        'não compareceu' => AppointmentStatus::NoShow,
    ]);

    it('não mexe em atendimento confirmado fora da sala ou do período', function (string $case): void {
        $appointment = match ($case) {
            'outra sala' => flaggingAppointment($this->clinic, Room::factory()->create(['clinic_id' => $this->clinic->id]), '2026-06-20 09:00:00', '2026-06-20 10:00:00', AppointmentStatus::Confirmed),
            'antes do período' => flaggingAppointment($this->clinic, $this->room, '2026-06-19 09:00:00', '2026-06-19 10:00:00', AppointmentStatus::Confirmed),
            'termina no início da manutenção' => flaggingAppointment($this->clinic, $this->room, '2026-06-20 07:00:00', '2026-06-20 08:00:00', AppointmentStatus::Confirmed),
            'começa no fim da manutenção' => flaggingAppointment($this->clinic, $this->room, '2026-06-22 18:00:00', '2026-06-22 19:00:00', AppointmentStatus::Confirmed),
            'excluído' => tap(flaggingAppointment($this->clinic, $this->room, '2026-06-20 09:00:00', '2026-06-20 10:00:00', AppointmentStatus::Confirmed))->delete(),
            'outra clínica' => (function (): Appointment {
                $outra = Clinic::factory()->create(['timezone' => FLAGGING_TIMEZONE]);

                return flaggingAppointment($outra, Room::factory()->create(['clinic_id' => $outra->id, 'name' => 'Sala 4']), '2026-06-20 09:00:00', '2026-06-20 10:00:00', AppointmentStatus::Confirmed);
            })(),
        };

        Passport::actingAs($this->admin);

        flaggingPostRoomWindow($this->room->id)
            ->assertCreated()
            ->assertJsonPath('data.flagged_for_review', 0);

        expect(flaggingRow($appointment)->status)->toBe(AppointmentStatus::Confirmed->value)
            ->and(flaggingRow($appointment)->review_reason)->toBeNull();
    })->with([
        'outra sala',
        'antes do período',
        'termina no início da manutenção',
        'começa no fim da manutenção',
        'excluído',
        'outra clínica',
    ]);
});

describe('Manutenção de sala em relação a agora', function (): void {
    it('não mexe em atendimento que já passou quando a manutenção é retroativa', function (): void {
        $passado = flaggingAppointment($this->clinic, $this->room, '2026-06-11 09:00:00', '2026-06-11 10:00:00', AppointmentStatus::Confirmed);

        Passport::actingAs($this->admin);

        $this->postJson('/api/v1/maintenance-windows', [
            'maintainable_type' => 'room',
            'maintainable_id' => $this->room->id,
            'starts_at' => '2026-06-10 08:00:00',
            'ends_at' => '2026-06-12 18:00:00',
        ])
            ->assertCreated()
            ->assertJsonPath('data.flagged_for_review', 0);

        expect(flaggingRow($passado)->status)->toBe(AppointmentStatus::Confirmed->value)
            ->and(flaggingRow($passado)->review_reason)->toBeNull();
    });

    it('marca só quem começa depois de agora quando a manutenção já está em andamento', function (): void {
        $comecouAntes = flaggingAppointment($this->clinic, $this->room, '2026-06-15 09:00:00', '2026-06-15 10:00:00', AppointmentStatus::Confirmed);
        $comecaAgora = flaggingAppointment($this->clinic, $this->room, '2026-06-15 10:00:00', '2026-06-15 11:00:00', AppointmentStatus::Confirmed);
        $comecaDepois = flaggingAppointment($this->clinic, $this->room, '2026-06-15 11:00:00', '2026-06-15 12:00:00', AppointmentStatus::Confirmed);

        Passport::actingAs($this->admin);

        $this->postJson('/api/v1/maintenance-windows', [
            'maintainable_type' => 'room',
            'maintainable_id' => $this->room->id,
            'starts_at' => '2026-06-15 08:00:00',
            'ends_at' => '2026-06-16 18:00:00',
        ])
            ->assertCreated()
            ->assertJsonPath('data.flagged_for_review', 1);

        expect(flaggingRow($comecouAntes)->status)->toBe(AppointmentStatus::Confirmed->value)
            ->and(flaggingRow($comecouAntes)->review_reason)->toBeNull()
            ->and(flaggingRow($comecaAgora)->status)->toBe(AppointmentStatus::Confirmed->value)
            ->and(flaggingRow($comecaAgora)->review_reason)->toBeNull()
            ->and(flaggingRow($comecaDepois)->status)->toBe(AppointmentStatus::Pending->value)
            ->and(flaggingRow($comecaDepois)->review_reason)->toBe('A sala Sala 4 estará em manutenção de 15/06/2026 08:00 a 16/06/2026 18:00. Combine um novo horário com o cliente.');
    });
});

describe('Reagendamento da manutenção de sala', function (): void {
    it('marca os atendimentos do novo período, regrava quem já estava em revisão e mantém marcados os do período anterior', function (): void {
        $doPeriodoAnterior = flaggingAppointment($this->clinic, $this->room, '2026-06-20 09:00:00', '2026-06-20 10:00:00', AppointmentStatus::Confirmed);
        $confirmadoNovo = flaggingAppointment($this->clinic, $this->room, '2026-07-01 10:00:00', '2026-07-01 11:00:00', AppointmentStatus::Confirmed);
        $jaEmRevisao = flaggingAppointment($this->clinic, $this->room, '2026-07-02 16:00:00', '2026-07-02 17:00:00', AppointmentStatus::Pending, 'O sábado deixou de ter funcionamento.');

        Passport::actingAs($this->admin);

        $id = flaggingPostRoomWindow($this->room->id)
            ->assertJsonPath('data.flagged_for_review', 1)
            ->json('data.id');

        $this->putJson('/api/v1/maintenance-windows/'.$id, [
            'starts_at' => '2026-07-01 09:30:00',
            'ends_at' => '2026-07-02 17:00:00',
        ])
            ->assertOk()
            ->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.flagged_for_review', 2);

        expect(flaggingRow($doPeriodoAnterior)->status)->toBe(AppointmentStatus::Pending->value)
            ->and(flaggingRow($doPeriodoAnterior)->review_reason)->toBe(FLAGGING_REASON_JUNE_20_TO_22)
            ->and(flaggingRow($confirmadoNovo)->status)->toBe(AppointmentStatus::Pending->value)
            ->and(flaggingRow($confirmadoNovo)->review_reason)->toBe(FLAGGING_REASON_JULY_01_TO_02)
            ->and(flaggingRow($jaEmRevisao)->review_reason)->toBe(FLAGGING_REASON_JULY_01_TO_02);
    });
});

describe('Atomicidade da manutenção de sala', function (): void {
    it('não grava a parada quando a marcação dos atendimentos falha', function (string $operation): void {
        $existente = MaintenanceWindow::factory()->create([
            'clinic_id' => $this->clinic->id,
            'maintainable_type' => Room::class,
            'maintainable_id' => $this->room->id,
            'starts_at' => Carbon::parse('2026-06-25 08:00:00', FLAGGING_TIMEZONE)->utc(),
            'ends_at' => Carbon::parse('2026-06-25 18:00:00', FLAGGING_TIMEZONE)->utc(),
        ]);

        // Falha antes de qualquer atendimento ser gravado; não reproduz a falha no meio do lote.
        $this->mock(AppointmentReviewFlagging::class)
            ->shouldReceive('flagUnderRoomMaintenance')
            ->andThrow(new RuntimeException('falha ao marcar atendimentos'));

        Passport::actingAs($this->admin);

        $response = $operation === 'agendar'
            ? flaggingPostRoomWindow($this->room->id)
            : $this->putJson('/api/v1/maintenance-windows/'.$existente->id, [
                'starts_at' => '2026-06-20 08:00:00',
                'ends_at' => '2026-06-22 18:00:00',
            ]);

        $response->assertServerError();

        $janelas = DB::table('maintenance_windows')->where('clinic_id', $this->clinic->id)->get();

        expect($janelas)->toHaveCount(1)
            ->and(Carbon::parse($janelas->first()->starts_at)->equalTo($existente->starts_at))->toBeTrue();
    })->with(['agendar', 'reagendar']);
});
