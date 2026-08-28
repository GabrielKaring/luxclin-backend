<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

function dashboardAppointment(Clinic $clinic, string $localMoment, AppointmentStatus $status = AppointmentStatus::Pending): Appointment
{
    $startsAt = dashboardLocal($clinic, $localMoment);

    return Appointment::factory()->create([
        'clinic_id' => $clinic->id,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $clinic->id]),
        'status' => $status,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addHour(),
        'cancelled_at' => $status === AppointmentStatus::Cancelled ? $startsAt : null,
    ]);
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
            ->assertExactJson(['data' => ['today' => [
                'date' => '2026-06-15',
                'total' => 5,
                'by_status' => dashboardCounts([
                    'pending' => 1,
                    'completed' => 2,
                    'cancelled' => 1,
                    'no_show' => 1,
                ]),
            ]]]);
    });

    it('devolve todos os status zerados quando a clínica não teve movimento no dia', function (): void {
        Passport::actingAs($this->admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertExactJson(['data' => ['today' => [
                'date' => '2026-06-15',
                'total' => 0,
                'by_status' => dashboardCounts(),
            ]]]);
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
