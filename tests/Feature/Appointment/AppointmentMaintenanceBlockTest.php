<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\Equipment;
use App\Models\MaintenanceWindow;
use App\Models\Procedure;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\EquipmentReservations;

uses(RefreshDatabase::class);

const BLOCK_TIMEZONE = 'America/Sao_Paulo';

function blockPark(string $type, string $id, string $clinicId, string $from, string $to): MaintenanceWindow
{
    return MaintenanceWindow::factory()->create([
        'clinic_id' => $clinicId,
        'maintainable_type' => $type,
        'maintainable_id' => $id,
        'starts_at' => Carbon::parse($from, BLOCK_TIMEZONE)->utc(),
        'ends_at' => Carbon::parse($to, BLOCK_TIMEZONE)->utc(),
    ]);
}

function blockPost(string $startsAt): TestResponse
{
    $test = test();

    Passport::actingAs($test->receptionist);

    return $test->postJson('/api/v1/appointments', [
        'client_id' => $test->client->id,
        'professional_id' => $test->professional->id,
        'procedure_id' => $test->procedure->id,
        'room_id' => $test->room->id,
        'starts_at' => $startsAt,
    ]);
}

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::parse('2026-06-15 10:00:00', BLOCK_TIMEZONE)->utc());

    $this->clinic = Clinic::factory()->create(['timezone' => BLOCK_TIMEZONE]);

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->receptionist = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->receptionist->assignRole('receptionist');

    $this->client = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->professional = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->professional->assignRole('professional');

    $this->room = Room::factory()->create(['clinic_id' => $this->clinic->id]);

    $this->procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'duration_minutes' => 60,
        'equipment_id' => null,
    ]);

    $this->procedure->professionals()->attach($this->professional->id);
});

describe('Agendamento em recurso parado para manutenção', function (): void {
    it('recusa agendar na sala durante a janela de manutenção', function (): void {
        blockPark(Room::class, $this->room->id, $this->clinic->id, '2026-06-16 08:00:00', '2026-06-16 18:00:00');

        blockPost('2026-06-16 09:00:00')
            ->assertStatus(422)
            ->assertJsonPath('details.room_id.0', 'Sala em manutenção no período escolhido.');
    });

    it('aceita agendar na mesma sala fora da janela', function (): void {
        blockPark(Room::class, $this->room->id, $this->clinic->id, '2026-06-16 08:00:00', '2026-06-16 12:00:00');

        blockPost('2026-06-16 14:00:00')->assertCreated();
    });

    it('recusa quando o atendimento apenas encosta no início da parada', function (): void {
        blockPark(Room::class, $this->room->id, $this->clinic->id, '2026-06-16 09:30:00', '2026-06-16 18:00:00');

        blockPost('2026-06-16 09:00:00')
            ->assertStatus(422)
            ->assertJsonPath('details.room_id.0', 'Sala em manutenção no período escolhido.');
    });

    it('aceita agendar encostado no fim da parada, sem sobrepor', function (): void {
        blockPark(Room::class, $this->room->id, $this->clinic->id, '2026-06-16 08:00:00', '2026-06-16 09:00:00');

        blockPost('2026-06-16 09:00:00')->assertCreated();
    });

    it('recusa quando qualquer um dos equipamentos do procedimento está parado', function (): void {
        $equipamentos = Equipment::factory()->count(2)->create(['clinic_id' => $this->clinic->id])->sortBy('id')->values();
        EquipmentReservations::require($this->procedure, ...$equipamentos);

        blockPark(Equipment::class, $equipamentos->last()->id, $this->clinic->id, '2026-06-16 08:00:00', '2026-06-16 18:00:00');

        blockPost('2026-06-16 09:00:00')
            ->assertStatus(422)
            ->assertJsonPath('details.procedure_id.0', 'O equipamento deste procedimento está em manutenção no período escolhido.');
    });

    it('ignora manutenção de outra clínica sobre um id igual', function (): void {
        $outra = Clinic::factory()->create(['timezone' => BLOCK_TIMEZONE]);
        blockPark(Room::class, $this->room->id, $outra->id, '2026-06-16 08:00:00', '2026-06-16 18:00:00');

        blockPost('2026-06-16 09:00:00')->assertCreated();
    });

    it('volta a aceitar o horário quando a parada é cancelada', function (): void {
        $janela = blockPark(Room::class, $this->room->id, $this->clinic->id, '2026-06-16 08:00:00', '2026-06-16 18:00:00');

        blockPost('2026-06-16 09:00:00')->assertStatus(422);

        $janela->delete();

        blockPost('2026-06-16 09:00:00')->assertCreated();
    });
});
