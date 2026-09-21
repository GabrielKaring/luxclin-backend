<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Equipment;
use App\Models\Procedure;
use App\Models\Room;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const DASHBOARD_URL = '/api/v1/dashboard';
const DASHBOARD_TIMEZONE = 'America/Sao_Paulo';
const DASHBOARD_LOCAL_NOON = '2026-06-15 12:00:00';

function dashboardMember(Clinic $clinic, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id]);
    $user->assignRole($role);

    return $user;
}

function dashboardLocal(Clinic $clinic, string $moment): CarbonImmutable
{
    return CarbonImmutable::parse($moment, $clinic->timezone)->utc();
}

function dashboardAppointment(Clinic $clinic, string $localMoment, AppointmentStatus $status = AppointmentStatus::Pending, array $resources = []): Appointment
{
    $startsAt = dashboardLocal($clinic, $localMoment);

    return Appointment::factory()->create([
        'clinic_id' => $clinic->id,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $clinic->id]),
        'status' => $status,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addHour(),
        'cancelled_at' => $status === AppointmentStatus::Cancelled ? $startsAt : null,
        ...$resources,
    ]);
}

function dashboardInactiveRoom(Clinic $clinic): Room
{
    return Room::factory()->inactive()->create(['clinic_id' => $clinic->id]);
}

function dashboardQueryCount(User $actor): int
{
    Passport::actingAs($actor);

    DB::flushQueryLog();
    DB::enableQueryLog();

    test()->getJson(DASHBOARD_URL)->assertOk();

    DB::disableQueryLog();

    return count(DB::getQueryLog());
}

function dashboardCounts(array $overrides = []): array
{
    $zeroed = array_fill_keys(AppointmentStatus::values(), 0);

    return [...$zeroed, ...$overrides];
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create(['timezone' => DASHBOARD_TIMEZONE]);
    $this->admin = dashboardMember($this->clinic, 'admin');

    $this->travelTo(dashboardLocal($this->clinic, DASHBOARD_LOCAL_NOON));
});

describe('GET /api/v1/dashboard', function (): void {
    it('soma no total todos os status do dia, inclusive cancelados e faltas', function (): void {
        dashboardAppointment($this->clinic, '2026-06-15 08:00:00', AppointmentStatus::Pending);
        dashboardAppointment($this->clinic, '2026-06-15 09:00:00', AppointmentStatus::Completed);
        dashboardAppointment($this->clinic, '2026-06-15 10:00:00', AppointmentStatus::Completed);
        dashboardAppointment($this->clinic, '2026-06-15 11:00:00', AppointmentStatus::Cancelled);
        dashboardAppointment($this->clinic, '2026-06-15 13:00:00', AppointmentStatus::NoShow);

        Passport::actingAs($this->admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertExactJson(['data' => [
                'today' => [
                    'date' => '2026-06-15',
                    'total' => 5,
                    'by_status' => dashboardCounts([
                        'pending' => 1,
                        'completed' => 2,
                        'cancelled' => 1,
                        'no_show' => 1,
                    ]),
                ],
                'month' => ['period' => '2026-06', 'procedures_completed' => 2],
                'inactive_resources' => [],
            ]]);
    });

    it('devolve todos os status zerados quando a clínica não teve movimento no dia', function (): void {
        Passport::actingAs($this->admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertExactJson(['data' => [
                'today' => [
                    'date' => '2026-06-15',
                    'total' => 0,
                    'by_status' => dashboardCounts(),
                ],
                'month' => ['period' => '2026-06', 'procedures_completed' => 0],
                'inactive_resources' => [],
            ]]);
    });

    it('conta o agendamento conforme o dia no fuso da clínica', function (string $localMoment, int $esperado): void {
        dashboardAppointment($this->clinic, $localMoment);

        Passport::actingAs($this->admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.today.total', $esperado)
            ->assertJsonPath('data.today.by_status.pending', $esperado);
    })->with([
        'último minuto do dia local' => ['2026-06-15 23:59:00', 1],
        'noite local que em UTC já é o dia seguinte' => ['2026-06-15 22:00:00', 1],
        'primeiro minuto do dia local seguinte' => ['2026-06-16 00:00:00', 0],
        'noite local de ontem que em UTC já é hoje' => ['2026-06-14 23:00:00', 0],
    ]);

    it('usa o dia local da clínica quando em UTC já virou a meia-noite', function (): void {
        $this->travelTo(dashboardLocal($this->clinic, '2026-06-15 21:30:00'));

        dashboardAppointment($this->clinic, '2026-06-15 21:00:00');

        Passport::actingAs($this->admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.today.date', '2026-06-15')
            ->assertJsonPath('data.today.total', 1);
    });

    it('não conta agendamento de outra clínica', function (): void {
        $outraClinica = Clinic::factory()->create(['timezone' => DASHBOARD_TIMEZONE]);

        dashboardAppointment($outraClinica, '2026-06-15 09:00:00');
        dashboardAppointment($outraClinica, '2026-06-15 10:00:00', AppointmentStatus::Completed);
        dashboardAppointment($this->clinic, '2026-06-15 09:00:00');

        Passport::actingAs($this->admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.today.total', 1)
            ->assertJsonPath('data.today.by_status', dashboardCounts(['pending' => 1]));
    });

    it('não conta agendamento excluído', function (): void {
        dashboardAppointment($this->clinic, '2026-06-15 09:00:00')->delete();

        Passport::actingAs($this->admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.today.total', 0);
    });

    it('libera o painel para quem administra a operação da clínica', function (string $role): void {
        Passport::actingAs(dashboardMember($this->clinic, $role));

        $this->getJson(DASHBOARD_URL)->assertOk();
    })->with(['admin', 'owner', 'receptionist']);

    it('recusa o painel a quem não administra a operação da clínica', function (string $role): void {
        Passport::actingAs(dashboardMember($this->clinic, $role));

        $this->getJson(DASHBOARD_URL)
            ->assertForbidden()
            ->assertJsonPath('error', true)
            ->assertJsonPath('code', 'FORBIDDEN');
    })->with(['professional', 'client']);

    it('recusa o painel sem autenticação', function (): void {
        $this->getJson(DASHBOARD_URL)
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');
    });
});

describe('GET /api/v1/dashboard — bloco do mês', function (): void {
    it('conta no mês apenas os atendimentos concluídos da clínica', function (): void {
        dashboardAppointment($this->clinic, '2026-06-02 09:00:00', AppointmentStatus::Completed);
        dashboardAppointment($this->clinic, '2026-06-10 09:00:00', AppointmentStatus::Completed);
        dashboardAppointment($this->clinic, '2026-06-11 09:00:00', AppointmentStatus::Cancelled);
        dashboardAppointment($this->clinic, '2026-06-12 09:00:00', AppointmentStatus::NoShow);
        dashboardAppointment($this->clinic, '2026-06-20 09:00:00', AppointmentStatus::Confirmed);

        Passport::actingAs($this->admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.month', ['period' => '2026-06', 'procedures_completed' => 2]);
    });

    it('atribui o atendimento concluído ao mês do fuso da clínica', function (string $localMoment, int $esperado): void {
        dashboardAppointment($this->clinic, $localMoment, AppointmentStatus::Completed);

        Passport::actingAs($this->admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.month.procedures_completed', $esperado);
    })->with([
        'primeiro instante do mês local' => ['2026-06-01 00:00:00', 1],
        'noite do último dia local, já julho em UTC' => ['2026-06-30 23:30:00', 1],
        'noite do último dia de maio local, já junho em UTC' => ['2026-05-31 23:30:00', 0],
        'primeiro instante do mês local seguinte' => ['2026-07-01 00:30:00', 0],
    ]);
});

describe('GET /api/v1/dashboard — recursos desativados com agenda pela frente', function (): void {
    it('alerta sobre o recurso desativado só enquanto o atendimento ainda espera acontecer', function (AppointmentStatus $status, bool $alerta): void {
        $room = dashboardInactiveRoom($this->clinic);
        dashboardAppointment($this->clinic, '2026-06-15 14:00:00', $status, ['room_id' => $room->id]);

        Passport::actingAs($this->admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.inactive_resources', $alerta
                ? [['type' => 'room', 'id' => $room->id, 'name' => $room->name]]
                : []);
    })->with([
        'pendente' => [AppointmentStatus::Pending, true],
        'confirmado' => [AppointmentStatus::Confirmed, true],
        'em atendimento' => [AppointmentStatus::InProgress, true],
        'concluído' => [AppointmentStatus::Completed, false],
        'cancelado' => [AppointmentStatus::Cancelled, false],
        'falta' => [AppointmentStatus::NoShow, false],
    ]);

    it('alerta a partir do início do dia local, não do instante atual', function (string $localMoment, bool $alerta): void {
        $room = dashboardInactiveRoom($this->clinic);
        dashboardAppointment($this->clinic, $localMoment, AppointmentStatus::Pending, ['room_id' => $room->id]);

        Passport::actingAs($this->admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertJsonCount($alerta ? 1 : 0, 'data.inactive_resources');
    })->with([
        'hoje, antes do horário atual' => ['2026-06-15 08:00:00', true],
        'amanhã' => ['2026-06-16 08:00:00', true],
        'ontem à noite' => ['2026-06-14 22:00:00', false],
    ]);

    it('não alerta sobre recurso ativo com atendimento pela frente', function (): void {
        $room = Room::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
        dashboardAppointment($this->clinic, '2026-06-16 08:00:00', AppointmentStatus::Pending, ['room_id' => $room->id]);

        Passport::actingAs($this->admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.inactive_resources', []);
    });

    it('não alerta quando o único atendimento pela frente foi excluído', function (): void {
        $room = dashboardInactiveRoom($this->clinic);
        dashboardAppointment($this->clinic, '2026-06-16 08:00:00', AppointmentStatus::Pending, ['room_id' => $room->id])->delete();

        Passport::actingAs($this->admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.inactive_resources', []);
    });

    it('não alerta sobre recurso desativado de outra clínica', function (): void {
        $outraClinica = Clinic::factory()->create(['timezone' => DASHBOARD_TIMEZONE]);
        $room = dashboardInactiveRoom($outraClinica);
        dashboardAppointment($outraClinica, '2026-06-16 08:00:00', AppointmentStatus::Pending, ['room_id' => $room->id]);

        Passport::actingAs($this->admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.inactive_resources', []);
    });

    it('identifica sala, equipamento e procedimento desativados pelo tipo correspondente', function (): void {
        $room = dashboardInactiveRoom($this->clinic);
        $equipment = Equipment::factory()->inactive()->create(['clinic_id' => $this->clinic->id]);
        $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => false]);

        dashboardAppointment($this->clinic, '2026-06-16 08:00:00', AppointmentStatus::Pending, [
            'room_id' => $room->id,
            'equipment_id' => $equipment->id,
            'procedure_id' => $procedure->id,
        ]);

        Passport::actingAs($this->admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertJsonCount(3, 'data.inactive_resources')
            ->assertJsonFragment(['type' => 'room', 'id' => $room->id, 'name' => $room->name])
            ->assertJsonFragment(['type' => 'equipment', 'id' => $equipment->id, 'name' => $equipment->name])
            ->assertJsonFragment(['type' => 'procedure', 'id' => $procedure->id, 'name' => $procedure->name]);
    });

    it('identifica sala, equipamento e procedimento excluídos pelo tipo correspondente', function (): void {
        $room = Room::factory()->create(['clinic_id' => $this->clinic->id]);
        $equipment = Equipment::factory()->create(['clinic_id' => $this->clinic->id]);
        $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);

        dashboardAppointment($this->clinic, '2026-06-16 08:00:00', AppointmentStatus::Pending, [
            'room_id' => $room->id,
            'equipment_id' => $equipment->id,
            'procedure_id' => $procedure->id,
        ]);

        $room->delete();
        $equipment->delete();
        $procedure->delete();

        Passport::actingAs($this->admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertJsonCount(3, 'data.inactive_resources')
            ->assertJsonFragment(['type' => 'room', 'id' => $room->id, 'name' => $room->name])
            ->assertJsonFragment(['type' => 'equipment', 'id' => $equipment->id, 'name' => $equipment->name])
            ->assertJsonFragment(['type' => 'procedure', 'id' => $procedure->id, 'name' => $procedure->name]);
    });

    it('lista a sala desativada e excluída uma vez só, e ignora a excluída sem agenda ou de outra clínica', function (): void {
        $desativadaEExcluida = dashboardInactiveRoom($this->clinic);
        dashboardAppointment($this->clinic, '2026-06-16 08:00:00', AppointmentStatus::Pending, ['room_id' => $desativadaEExcluida->id]);
        $desativadaEExcluida->delete();

        Room::factory()->create(['clinic_id' => $this->clinic->id])->delete();

        $outraClinica = Clinic::factory()->create(['timezone' => DASHBOARD_TIMEZONE]);
        $roomAlheia = Room::factory()->create(['clinic_id' => $outraClinica->id]);
        dashboardAppointment($outraClinica, '2026-06-16 08:00:00', AppointmentStatus::Pending, ['room_id' => $roomAlheia->id]);
        $roomAlheia->delete();

        Passport::actingAs($this->admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.inactive_resources', [
                ['type' => 'room', 'id' => $desativadaEExcluida->id, 'name' => $desativadaEExcluida->name],
            ]);
    });
});

describe('GET /api/v1/dashboard — forma do payload', function (): void {
    it('devolve o mesmo payload para todo papel que administra a operação', function (): void {
        $room = dashboardInactiveRoom($this->clinic);
        dashboardAppointment($this->clinic, '2026-06-15 09:00:00', AppointmentStatus::Completed);
        dashboardAppointment($this->clinic, '2026-06-16 08:00:00', AppointmentStatus::Pending, ['room_id' => $room->id]);

        $payloads = array_map(function (string $role): array {
            Passport::actingAs(dashboardMember($this->clinic, $role));

            return $this->getJson(DASHBOARD_URL)->assertOk()->json('data');
        }, ['admin', 'owner', 'receptionist']);

        expect(array_keys($payloads[0]))->toBe(['today', 'month', 'inactive_resources'])
            ->and($payloads[1])->toBe($payloads[0])
            ->and($payloads[2])->toBe($payloads[0]);
    });
});

describe('GET /api/v1/dashboard — custo no banco', function (): void {
    it('consulta o banco o mesmo número de vezes com um agendamento e com um dia cheio de agendamentos e recursos desativados', function (): void {
        dashboardAppointment($this->clinic, '2026-06-15 09:00:00');

        $movimentada = Clinic::factory()->create(['timezone' => DASHBOARD_TIMEZONE]);
        $gerente = dashboardMember($movimentada, 'admin');

        foreach (range(1, 12) as $hora) {
            dashboardAppointment($movimentada, sprintf('2026-06-15 %02d:00:00', $hora), AppointmentStatus::Completed);
        }

        foreach (range(1, 3) as $ignorado) {
            dashboardAppointment($movimentada, '2026-06-16 08:00:00', AppointmentStatus::Pending, [
                'room_id' => dashboardInactiveRoom($movimentada)->id,
                'equipment_id' => Equipment::factory()->inactive()->create(['clinic_id' => $movimentada->id])->id,
                'procedure_id' => Procedure::factory()->create(['clinic_id' => $movimentada->id, 'is_active' => false])->id,
            ]);
        }

        $comVolume = dashboardQueryCount($gerente);
        $enxuta = dashboardQueryCount($this->admin);

        Passport::actingAs($gerente);
        $painel = $this->getJson(DASHBOARD_URL)->assertOk();

        expect($painel->json('data.today.total'))->toBe(12)
            ->and($painel->json('data.inactive_resources'))->toHaveCount(9)
            ->and($comVolume)->toBe($enxuta);
    });
});
