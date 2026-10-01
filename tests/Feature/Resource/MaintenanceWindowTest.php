<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\Equipment;
use App\Models\MaintenanceWindow;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const MAINTENANCE_URL = '/api/v1/maintenance-windows';
const MAINTENANCE_TIMEZONE = 'America/Sao_Paulo';

function maintenanceAdmin(Clinic $clinic): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $admin = User::factory()->create(['clinic_id' => $clinic->id]);
    $admin->assignRole('admin');

    return $admin;
}

function maintenanceWindow(Clinic $clinic, Room $room, string $from, string $to): MaintenanceWindow
{
    return MaintenanceWindow::factory()->create([
        'clinic_id' => $clinic->id,
        'maintainable_type' => Room::class,
        'maintainable_id' => $room->id,
        'starts_at' => Carbon::parse($from, $clinic->timezone)->utc(),
        'ends_at' => Carbon::parse($to, $clinic->timezone)->utc(),
    ]);
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create(['timezone' => MAINTENANCE_TIMEZONE]);
    $this->admin = maintenanceAdmin($this->clinic);
    $this->room = Room::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Sala 4']);

    $this->travelTo(Carbon::parse('2026-06-15 10:00:00', MAINTENANCE_TIMEZONE)->utc());
});

describe('Manutenção — agendamento da parada', function (): void {
    it('agenda a parada de uma sala com período no fuso da clínica', function (): void {
        Passport::actingAs($this->admin);

        $this->postJson(MAINTENANCE_URL, [
            'maintainable_type' => 'room',
            'maintainable_id' => $this->room->id,
            'starts_at' => '2026-06-20 08:00:00',
            'ends_at' => '2026-06-22 18:00:00',
            'notes' => 'Troca da lâmpada do laser.',
        ])
            ->assertCreated()
            ->assertJsonPath('data.resource.type', 'room')
            ->assertJsonPath('data.resource.id', $this->room->id)
            ->assertJsonPath('data.notes', 'Troca da lâmpada do laser.');

        expect(MaintenanceWindow::query()->where('clinic_id', $this->clinic->id)->count())->toBe(1);
    });

    it('agenda a parada de um equipamento', function (): void {
        $equipamento = Equipment::factory()->create(['clinic_id' => $this->clinic->id]);

        Passport::actingAs($this->admin);

        $this->postJson(MAINTENANCE_URL, [
            'maintainable_type' => 'equipment',
            'maintainable_id' => $equipamento->id,
            'starts_at' => '2026-06-20 08:00:00',
            'ends_at' => '2026-06-20 18:00:00',
        ])
            ->assertCreated()
            ->assertJsonPath('data.resource.type', 'equipment')
            ->assertJsonPath('data.resource.id', $equipamento->id)
            ->assertJsonPath('data.flagged_for_review', 0);
    });

    it('recusa fim anterior ou igual ao início', function (): void {
        Passport::actingAs($this->admin);

        $this->postJson(MAINTENANCE_URL, [
            'maintainable_type' => 'room',
            'maintainable_id' => $this->room->id,
            'starts_at' => '2026-06-20 18:00:00',
            'ends_at' => '2026-06-20 08:00:00',
        ])
            ->assertStatus(422)
            ->assertJsonPath('details.ends_at.0', 'O fim da manutenção precisa ser depois do início.');
    });

    it('recusa recurso de outra clínica', function (): void {
        $outra = Clinic::factory()->create(['timezone' => MAINTENANCE_TIMEZONE]);
        $salaAlheia = Room::factory()->create(['clinic_id' => $outra->id]);

        Passport::actingAs($this->admin);

        $this->postJson(MAINTENANCE_URL, [
            'maintainable_type' => 'room',
            'maintainable_id' => $salaAlheia->id,
            'starts_at' => '2026-06-20 08:00:00',
            'ends_at' => '2026-06-20 18:00:00',
        ])
            ->assertStatus(422)
            ->assertJsonPath('details.maintainable_id.0', 'Recurso não encontrado nesta clínica.');
    });

    it('recusa tipo de recurso que não entra em manutenção', function (string $type): void {
        Passport::actingAs($this->admin);

        $this->postJson(MAINTENANCE_URL, [
            'maintainable_type' => $type,
            'maintainable_id' => $this->room->id,
            'starts_at' => '2026-06-20 08:00:00',
            'ends_at' => '2026-06-20 18:00:00',
        ])
            ->assertStatus(422)
            ->assertJsonPath('details.maintainable_type.0', 'Recurso inválido. Use room ou equipment.');

        expect(MaintenanceWindow::query()->count())->toBe(0);
    })->with(['desconhecido' => 'professional', 'procedimento' => 'procedure']);
});

describe('Manutenção — listagem e remoção', function (): void {
    it('lista só as paradas da própria clínica', function (): void {
        maintenanceWindow($this->clinic, $this->room, '2026-06-20 08:00:00', '2026-06-22 18:00:00');

        $outra = Clinic::factory()->create(['timezone' => MAINTENANCE_TIMEZONE]);
        maintenanceWindow($outra, Room::factory()->create(['clinic_id' => $outra->id]), '2026-06-20 08:00:00', '2026-06-22 18:00:00');

        Passport::actingAs($this->admin);

        $this->getJson(MAINTENANCE_URL)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.resource.name', 'Sala 4')
            ->assertJsonMissingPath('data.0.flagged_for_review');
    });

    it('lista vigentes e futuras pela data de início antes das encerradas, da que terminou por último', function (): void {
        $encerradaAntiga = maintenanceWindow($this->clinic, $this->room, '2026-06-01 08:00:00', '2026-06-02 18:00:00');
        $futuraDistante = maintenanceWindow($this->clinic, $this->room, '2026-07-01 08:00:00', '2026-07-02 18:00:00');
        $encerradaRecente = maintenanceWindow($this->clinic, $this->room, '2026-06-10 08:00:00', '2026-06-12 18:00:00');
        $vigente = maintenanceWindow($this->clinic, $this->room, '2026-06-14 08:00:00', '2026-06-16 18:00:00');
        $futuraProxima = maintenanceWindow($this->clinic, $this->room, '2026-06-20 08:00:00', '2026-06-22 18:00:00');

        Passport::actingAs($this->admin);

        $ids = $this->getJson(MAINTENANCE_URL)->assertOk()->json('data.*.id');

        expect($ids)->toBe([
            $vigente->id,
            $futuraProxima->id,
            $futuraDistante->id,
            $encerradaRecente->id,
            $encerradaAntiga->id,
        ]);
    });

    it('cancela a parada e libera o período', function (): void {
        $janela = maintenanceWindow($this->clinic, $this->room, '2026-06-20 08:00:00', '2026-06-22 18:00:00');

        Passport::actingAs($this->admin);

        $this->deleteJson(MAINTENANCE_URL.'/'.$janela->id)->assertNoContent();

        expect(MaintenanceWindow::query()->where('clinic_id', $this->clinic->id)->count())->toBe(0);
    });

    it('não cancela parada de outra clínica', function (): void {
        $outra = Clinic::factory()->create(['timezone' => MAINTENANCE_TIMEZONE]);
        $alheia = maintenanceWindow($outra, Room::factory()->create(['clinic_id' => $outra->id]), '2026-06-20 08:00:00', '2026-06-22 18:00:00');

        Passport::actingAs($this->admin);

        $this->deleteJson(MAINTENANCE_URL.'/'.$alheia->id)->assertNotFound();
    });

    it('recusa quem não administra a clínica', function (string $role): void {
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
        $membro = User::factory()->create(['clinic_id' => $this->clinic->id]);
        $membro->assignRole($role);

        Passport::actingAs($membro);

        $this->getJson(MAINTENANCE_URL)->assertForbidden();
    })->with(['professional', 'receptionist']);
});
