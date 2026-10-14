<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\ClinicBusinessHour;
use App\Models\Equipment;
use App\Models\MaintenanceWindow;
use App\Models\Procedure;
use App\Models\Room;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\EquipmentReservations;

uses(RefreshDatabase::class);

const EQUIPMENT_OCCUPANCY_URL = '/api/v1/equipment/occupancy';
const EQUIPMENT_OCCUPANCY_TIMEZONE = 'America/Sao_Paulo';

function equipmentOccupancyClinic(bool $openToday = true): Clinic
{
    $clinic = Clinic::factory()->create(['timezone' => EQUIPMENT_OCCUPANCY_TIMEZONE]);

    ClinicBusinessHour::query()
        ->where('clinic_id', $clinic->id)
        ->update([
            'is_open' => $openToday,
            'opening_time' => $openToday ? '08:00:00' : null,
            'closing_time' => $openToday ? '18:00:00' : null,
        ]);

    return $clinic;
}

function equipmentOccupancyMember(Clinic $clinic): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $member = User::factory()->create(['clinic_id' => $clinic->id]);
    $member->assignRole('admin');

    return $member;
}

function equipmentOccupancyItem(Clinic $clinic, string $name, array $attributes = []): Equipment
{
    return Equipment::factory()->create(['clinic_id' => $clinic->id, 'name' => $name, ...$attributes]);
}

function equipmentOccupancyBooking(Clinic $clinic, Equipment $equipment, string $from, string $to, AppointmentStatus $status = AppointmentStatus::Confirmed): Appointment
{
    $appointment = Appointment::factory()->create([
        'clinic_id' => $clinic->id,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $clinic->id]),
        'room_id' => null,
        'status' => $status,
        'starts_at' => CarbonImmutable::parse($from, $clinic->timezone)->utc(),
        'ends_at' => CarbonImmutable::parse($to, $clinic->timezone)->utc(),
        'cancelled_at' => $status === AppointmentStatus::Cancelled
            ? CarbonImmutable::parse($from, $clinic->timezone)->utc()
            : null,
    ]);

    return EquipmentReservations::reserve($appointment, $equipment);
}

function equipmentOccupancyMaintenance(Clinic $clinic, Room|Equipment $resource, string $from, string $to): MaintenanceWindow
{
    return MaintenanceWindow::factory()->create([
        'clinic_id' => $clinic->id,
        'maintainable_type' => $resource::class,
        'maintainable_id' => $resource->id,
        'starts_at' => CarbonImmutable::parse($from, $clinic->timezone)->utc(),
        'ends_at' => CarbonImmutable::parse($to, $clinic->timezone)->utc(),
    ]);
}

beforeEach(function (): void {
    $this->clinic = equipmentOccupancyClinic();
    $this->admin = equipmentOccupancyMember($this->clinic);

    $this->travelTo(CarbonImmutable::parse('2026-06-15 10:00:00', EQUIPMENT_OCCUPANCY_TIMEZONE)->utc());
});

describe('GET /api/v1/equipment/occupancy', function (): void {
    it('devolve o resumo do dia e os aparelhos por nome, com a sala fixa ou nula', function (): void {
        $sala = Room::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Sala 1']);
        $semSala = equipmentOccupancyItem($this->clinic, 'Zeltiq');
        $naSala = equipmentOccupancyItem($this->clinic, 'Laser Lavieen', ['room_id' => $sala->id]);

        Passport::actingAs($this->admin);

        $body = $this->getJson(EQUIPMENT_OCCUPANCY_URL)->assertOk()->json('data');

        expect(array_keys($body))->toBe(['date', 'rate', 'busy_minutes', 'available_minutes', 'maintenance_upcoming', 'equipment'])
            ->and($body['date'])->toBe('2026-06-15')
            ->and(array_keys($body['equipment'][0]))->toBe(['id', 'name', 'room', 'is_active', 'status', 'rate', 'busy_minutes', 'in_use', 'maintenance'])
            ->and(array_column($body['equipment'], 'id'))->toBe([$naSala->id, $semSala->id])
            ->and($body['equipment'][0]['room'])->toBe(['id' => $sala->id, 'name' => 'Sala 1'])
            ->and($body['equipment'][1]['room'])->toBeNull();
    });

    it('divide o minuto reservado, recortado no expediente, pelo expediente de cada aparelho ativo', function (): void {
        $laser = equipmentOccupancyItem($this->clinic, 'Laser');
        $ultrassom = equipmentOccupancyItem($this->clinic, 'Ultrassom');

        equipmentOccupancyBooking($this->clinic, $laser, '2026-06-15 07:00:00', '2026-06-15 13:00:00');
        equipmentOccupancyBooking($this->clinic, $ultrassom, '2026-06-15 17:00:00', '2026-06-15 20:00:00');

        Passport::actingAs($this->admin);

        $this->getJson(EQUIPMENT_OCCUPANCY_URL)
            ->assertOk()
            ->assertJsonPath('data.available_minutes', 1200)
            ->assertJsonPath('data.busy_minutes', 360)
            ->assertJsonPath('data.rate', 30)
            ->assertJsonPath('data.equipment.0.busy_minutes', 300)
            ->assertJsonPath('data.equipment.0.rate', 50)
            ->assertJsonPath('data.equipment.1.busy_minutes', 60)
            ->assertJsonPath('data.equipment.1.rate', 10);
    });

    it('não devolve taxa quando não há minuto disponível', function (bool $openToday, bool $active): void {
        $this->clinic = equipmentOccupancyClinic($openToday);
        $this->admin = equipmentOccupancyMember($this->clinic);
        equipmentOccupancyItem($this->clinic, 'Laser', ['is_active' => $active]);

        Passport::actingAs($this->admin);

        $this->getJson(EQUIPMENT_OCCUPANCY_URL)
            ->assertOk()
            ->assertJsonPath('data.rate', null)
            ->assertJsonPath('data.available_minutes', 0)
            ->assertJsonPath('data.equipment.0.rate', null);
    })->with([
        'dia fechado' => [false, true],
        'nenhum aparelho ativo' => [true, false],
    ]);

    it('dá ao aparelho o estado de agora, com inativo acima de manutenção, manutenção acima de uso e livre por último', function (): void {
        $inativo = equipmentOccupancyItem($this->clinic, 'A inativo', ['is_active' => false]);
        $parado = equipmentOccupancyItem($this->clinic, 'B parado');
        $emUso = equipmentOccupancyItem($this->clinic, 'C em uso');
        $livre = equipmentOccupancyItem($this->clinic, 'D livre');

        equipmentOccupancyMaintenance($this->clinic, $inativo, '2026-06-15 08:00:00', '2026-06-15 12:00:00');
        equipmentOccupancyBooking($this->clinic, $inativo, '2026-06-15 09:30:00', '2026-06-15 11:00:00');

        $janela = equipmentOccupancyMaintenance($this->clinic, $parado, '2026-06-15 08:00:00', '2026-06-16 18:00:00');
        $atendimentoNaManutencao = equipmentOccupancyBooking($this->clinic, $parado, '2026-06-15 09:30:00', '2026-06-15 11:00:00');

        $emCurso = equipmentOccupancyBooking($this->clinic, $emUso, '2026-06-15 09:30:00', '2026-06-15 11:15:00', AppointmentStatus::InProgress);

        equipmentOccupancyBooking($this->clinic, $livre, '2026-06-15 09:30:00', '2026-06-15 11:00:00', AppointmentStatus::Cancelled);
        equipmentOccupancyBooking($this->clinic, $livre, '2026-06-15 08:00:00', '2026-06-15 09:00:00');

        Passport::actingAs($this->admin);

        $this->getJson(EQUIPMENT_OCCUPANCY_URL)
            ->assertOk()
            ->assertJsonPath('data.equipment.0.status', 'inactive')
            ->assertJsonPath('data.equipment.1.status', 'maintenance')
            ->assertJsonPath('data.equipment.1.maintenance.window_id', $janela->id)
            ->assertJsonPath('data.equipment.1.in_use.appointment_id', $atendimentoNaManutencao->id)
            ->assertJsonPath('data.equipment.2.status', 'in_use')
            ->assertJsonPath('data.equipment.2.maintenance', null)
            ->assertJsonPath('data.equipment.2.in_use.appointment_id', $emCurso->id)
            ->assertJsonPath('data.equipment.2.in_use.client_name', $emCurso->client->name)
            ->assertJsonPath('data.equipment.2.in_use.professional_name', $emCurso->professional->name)
            ->assertJsonPath('data.equipment.2.in_use.ends_at', $emCurso->ends_at->toIso8601String())
            ->assertJsonPath('data.equipment.3.status', 'free')
            ->assertJsonPath('data.equipment.3.in_use', null)
            ->assertJsonPath('data.equipment.3.maintenance', null);
    });

    it('lista o aparelho inativo sem taxa e sem minuto, fora do total, e omite o excluído', function (): void {
        $ativo = equipmentOccupancyItem($this->clinic, 'Laser');
        $inativo = equipmentOccupancyItem($this->clinic, 'Ultrassom', ['is_active' => false]);
        $excluido = equipmentOccupancyItem($this->clinic, 'Criolipólise');

        equipmentOccupancyBooking($this->clinic, $ativo, '2026-06-15 08:00:00', '2026-06-15 09:00:00');
        equipmentOccupancyBooking($this->clinic, $inativo, '2026-06-15 08:00:00', '2026-06-15 12:00:00');
        equipmentOccupancyBooking($this->clinic, $excluido, '2026-06-15 08:00:00', '2026-06-15 12:00:00');
        $excluido->delete();

        Passport::actingAs($this->admin);

        $this->getJson(EQUIPMENT_OCCUPANCY_URL)
            ->assertOk()
            ->assertJsonCount(2, 'data.equipment')
            ->assertJsonPath('data.available_minutes', 600)
            ->assertJsonPath('data.busy_minutes', 60)
            ->assertJsonPath('data.rate', 10)
            ->assertJsonPath('data.equipment.1.id', $inativo->id)
            ->assertJsonPath('data.equipment.1.is_active', false)
            ->assertJsonPath('data.equipment.1.rate', null)
            ->assertJsonPath('data.equipment.1.busy_minutes', 0);
    });

    it('não conta a reserva do atendimento que libera a agenda', function (AppointmentStatus $status): void {
        $laser = equipmentOccupancyItem($this->clinic, 'Laser');
        equipmentOccupancyBooking($this->clinic, $laser, '2026-06-15 08:00:00', '2026-06-15 12:00:00', $status);

        Passport::actingAs($this->admin);

        $this->getJson(EQUIPMENT_OCCUPANCY_URL)
            ->assertOk()
            ->assertJsonPath('data.busy_minutes', 0)
            ->assertJsonPath('data.rate', 0)
            ->assertJsonPath('data.equipment.0.busy_minutes', 0);
    })->with([
        'cancelado' => [AppointmentStatus::Cancelled],
        'falta' => [AppointmentStatus::NoShow],
    ]);

    it('conta como manutenção futura só a de aparelho, enquanto a ocupação das salas segue contando sala e aparelho', function (): void {
        $sala = Room::factory()->create(['clinic_id' => $this->clinic->id]);
        $laser = equipmentOccupancyItem($this->clinic, 'Laser');

        equipmentOccupancyMaintenance($this->clinic, $sala, '2026-06-20 08:00:00', '2026-06-20 12:00:00');
        equipmentOccupancyMaintenance($this->clinic, $laser, '2026-06-22 08:00:00', '2026-06-22 12:00:00');

        Passport::actingAs($this->admin);

        $this->getJson(EQUIPMENT_OCCUPANCY_URL)
            ->assertOk()
            ->assertJsonPath('data.maintenance_upcoming', 1);

        $this->getJson('/api/v1/rooms/occupancy')
            ->assertOk()
            ->assertJsonPath('data.maintenance_upcoming', 2);
    });

    it('não entrega aparelho nem reserva de outra clínica', function (): void {
        $outra = equipmentOccupancyClinic();
        $alheio = equipmentOccupancyItem($outra, 'Laser alheio');
        equipmentOccupancyBooking($outra, $alheio, '2026-06-15 08:00:00', '2026-06-15 12:00:00');
        equipmentOccupancyMaintenance($outra, $alheio, '2026-06-20 08:00:00', '2026-06-20 12:00:00');

        $proprio = equipmentOccupancyItem($this->clinic, 'Laser próprio');

        Passport::actingAs($this->admin);

        $this->getJson(EQUIPMENT_OCCUPANCY_URL)
            ->assertOk()
            ->assertJsonCount(1, 'data.equipment')
            ->assertJsonPath('data.equipment.0.id', $proprio->id)
            ->assertJsonPath('data.busy_minutes', 0)
            ->assertJsonPath('data.maintenance_upcoming', 0);
    });

    it('abre a ocupação dos aparelhos à clínica sem assinatura com a limitação de módulos ligada', function (): void {
        config(['billing.enforce_modules' => true]);
        equipmentOccupancyItem($this->clinic, 'Laser');

        Passport::actingAs($this->admin);

        $this->getJson(EQUIPMENT_OCCUPANCY_URL)->assertOk();
    });
});
