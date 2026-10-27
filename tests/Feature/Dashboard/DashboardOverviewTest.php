<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\ConflictBlockedOperation;
use App\Enums\PlanCode;
use App\Enums\ResourceConflictKind;
use App\Enums\Weekday;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\ClinicBusinessHour;
use App\Models\ConflictBlockedEvent;
use App\Models\Equipment;
use App\Models\Procedure;
use App\Models\Room;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\EquipmentReservations;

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

function dashboardWarmPermissionCache(User ...$actors): void
{
    foreach ($actors as $actor) {
        dashboardQueryCount($actor);
    }
}

function dashboardEmptyOccupancy(): array
{
    return [
        'rate' => null,
        'busy_minutes' => 0,
        'available_minutes' => 0,
        'rooms' => [],
        'comparison' => ['date' => '2026-06-14', 'rate' => null, 'delta_points' => null],
    ];
}

function dashboardNoShow(int $count = 0, ?string $amount = '0.00', int $previousCount = 0, ?string $previousAmount = '0.00', ?int $deltaPercent = null, string $previousPeriod = '2026-05'): array
{
    return [
        'count' => $count,
        'amount' => $amount,
        'comparison' => ['period' => $previousPeriod, 'count' => $previousCount, 'amount' => $previousAmount, 'delta_percent' => $deltaPercent],
    ];
}

function dashboardMonth(int $completed, int $previousCompleted = 0, ?int $deltaPercent = null, ?array $noShow = null): array
{
    return [
        'period' => '2026-06',
        'procedures_completed' => $completed,
        'comparison' => ['period' => '2026-05', 'procedures_completed' => $previousCompleted, 'delta_percent' => $deltaPercent],
        'conflicts_blocked' => 0,
        'no_show' => $noShow ?? dashboardNoShow(),
    ];
}

function dashboardConflictBlocked(Clinic $clinic, array $attributes = []): ConflictBlockedEvent
{
    return ConflictBlockedEvent::factory()->create([
        'clinic_id' => $clinic->id,
        'actor_id' => User::factory()->create(['clinic_id' => $clinic->id])->id,
        'kind' => ResourceConflictKind::Room,
        'requested_starts_at' => dashboardLocal($clinic, '2026-06-20 10:00:00'),
        ...$attributes,
    ]);
}

function dashboardCloseOn(Clinic $clinic, Weekday $weekday): void
{
    ClinicBusinessHour::query()
        ->where('clinic_id', $clinic->id)
        ->where('weekday', $weekday->value)
        ->update(['is_open' => false, 'opening_time' => null, 'closing_time' => null]);
}

function dashboardRevenue(string $today = '0.00', string $previous = '0.00', ?int $deltaPercent = null): array
{
    return ['today' => $today, 'previous' => $previous, 'delta_percent' => $deltaPercent];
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
        dashboardAppointment($this->clinic, '2026-06-15 08:00:00', AppointmentStatus::Pending, ['price' => 100.0]);
        dashboardAppointment($this->clinic, '2026-06-15 09:00:00', AppointmentStatus::Completed, ['price' => 100.0]);
        dashboardAppointment($this->clinic, '2026-06-15 10:00:00', AppointmentStatus::Completed, ['price' => 100.0]);
        dashboardAppointment($this->clinic, '2026-06-15 11:00:00', AppointmentStatus::Cancelled, ['price' => 100.0]);
        dashboardAppointment($this->clinic, '2026-06-15 13:00:00', AppointmentStatus::NoShow, ['price' => 100.0]);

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
                    'comparison' => [
                        'date' => '2026-06-14',
                        'total' => 0,
                        'by_status' => dashboardCounts(),
                        'delta' => 5,
                        'delta_percent' => null,
                    ],
                    'occupancy' => dashboardEmptyOccupancy(),
                    'revenue' => dashboardRevenue('200.00'),
                ],
                'month' => dashboardMonth(2, noShow: dashboardNoShow(1, '100.00')),
                'inactive_resources' => [],
            ]]);
    });

    it('compara o dia com o anterior, em percentual e em números absolutos', function (): void {
        dashboardAppointment($this->clinic, '2026-06-14 08:00:00', AppointmentStatus::Completed);
        dashboardAppointment($this->clinic, '2026-06-14 09:00:00', AppointmentStatus::Pending);
        dashboardAppointment($this->clinic, '2026-06-14 10:00:00', AppointmentStatus::Pending);
        dashboardAppointment($this->clinic, '2026-06-14 11:00:00', AppointmentStatus::Pending);

        dashboardAppointment($this->clinic, '2026-06-15 08:00:00', AppointmentStatus::Confirmed);
        dashboardAppointment($this->clinic, '2026-06-15 09:00:00', AppointmentStatus::Confirmed);
        dashboardAppointment($this->clinic, '2026-06-15 10:00:00', AppointmentStatus::Pending);
        dashboardAppointment($this->clinic, '2026-06-15 11:00:00', AppointmentStatus::Pending);
        dashboardAppointment($this->clinic, '2026-06-15 13:00:00', AppointmentStatus::Pending);

        Passport::actingAs($this->admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.today.total', 5)
            ->assertJsonPath('data.today.comparison.date', '2026-06-14')
            ->assertJsonPath('data.today.comparison.total', 4)
            ->assertJsonPath('data.today.comparison.by_status.pending', 3)
            ->assertJsonPath('data.today.comparison.delta', 1)
            ->assertJsonPath('data.today.comparison.delta_percent', 25);
    });

    it('soma a receita realizada do dia com centavos e compara com a do dia anterior', function (): void {
        dashboardAppointment($this->clinic, '2026-06-14 09:00:00', AppointmentStatus::Completed, ['price' => 400.0]);
        dashboardAppointment($this->clinic, '2026-06-15 09:00:00', AppointmentStatus::Completed, ['price' => 300.0]);
        dashboardAppointment($this->clinic, '2026-06-15 10:00:00', AppointmentStatus::Completed, ['price' => 200.5]);
        dashboardAppointment($this->clinic, '2026-06-15 11:00:00', AppointmentStatus::Pending, ['price' => 900.0]);

        Passport::actingAs($this->admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.today.revenue.today', '500.50')
            ->assertJsonPath('data.today.revenue.previous', '400.00')
            ->assertJsonPath('data.today.revenue.delta_percent', 25);
    });

    it('conta o dia anterior pelo calendário da clínica, não por 24 horas cheias', function (): void {
        dashboardAppointment($this->clinic, '2026-06-14 23:30:00', AppointmentStatus::Completed);
        dashboardAppointment($this->clinic, '2026-06-15 00:30:00', AppointmentStatus::Pending);

        Passport::actingAs($this->admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.today.total', 1)
            ->assertJsonPath('data.today.comparison.total', 1)
            ->assertJsonPath('data.today.comparison.by_status.completed', 1);
    });

    it('conta o agendamento conforme o dia no fuso da clínica', function (string $localMoment, int $esperado): void {
        dashboardAppointment($this->clinic, $localMoment);

        Passport::actingAs($this->admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.today.total', $esperado)
            ->assertJsonPath('data.today.by_status.pending', $esperado);
    })->with([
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
            ->assertJsonPath('data.today.by_status', dashboardCounts(['pending' => 1]))
            ->assertJsonPath('data.today.revenue', dashboardRevenue());
    });

    it('não conta agendamento excluído', function (): void {
        dashboardAppointment($this->clinic, '2026-06-15 09:00:00')->delete();

        Passport::actingAs($this->admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.today.total', 0);
    });
});

describe('GET /api/v1/dashboard — bloco do mês', function (): void {
    it('conta no mês apenas os atendimentos concluídos da clínica', function (): void {
        dashboardAppointment($this->clinic, '2026-06-02 09:00:00', AppointmentStatus::Completed);
        dashboardAppointment($this->clinic, '2026-06-10 09:00:00', AppointmentStatus::Completed);
        dashboardAppointment($this->clinic, '2026-06-11 09:00:00', AppointmentStatus::Cancelled);
        dashboardAppointment($this->clinic, '2026-06-12 09:00:00', AppointmentStatus::NoShow, ['price' => 80.0]);
        dashboardAppointment($this->clinic, '2026-06-20 09:00:00', AppointmentStatus::Confirmed);

        Passport::actingAs($this->admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.month', dashboardMonth(2, noShow: dashboardNoShow(1, '80.00')));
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

describe('GET /api/v1/dashboard — faltas do mês', function (): void {
    it('conta e soma pelo preço gravado no atendimento as faltas do mês até hoje e as do mês anterior até o mesmo dia, no fuso da clínica', function (): void {
        $procedimentoReajustado = ['procedure_id' => Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'price' => 999.0])->id];

        dashboardAppointment($this->clinic, '2026-04-30 23:30:00', AppointmentStatus::NoShow, ['price' => 1.0]);
        dashboardAppointment($this->clinic, '2026-05-01 00:00:00', AppointmentStatus::NoShow, ['price' => 100.0]);
        dashboardAppointment($this->clinic, '2026-05-10 09:00:00', AppointmentStatus::NoShow, ['price' => 50.0]);
        dashboardAppointment($this->clinic, '2026-05-12 09:00:00', AppointmentStatus::Completed, ['price' => 1.0]);
        dashboardAppointment($this->clinic, '2026-05-15 23:30:00', AppointmentStatus::NoShow, ['price' => 200.25]);
        dashboardAppointment($this->clinic, '2026-05-16 00:00:00', AppointmentStatus::NoShow, ['price' => 1.0]);

        dashboardAppointment($this->clinic, '2026-06-01 00:00:00', AppointmentStatus::NoShow, ['price' => 150.0, ...$procedimentoReajustado]);
        dashboardAppointment($this->clinic, '2026-06-11 09:00:00', AppointmentStatus::Cancelled, ['price' => 1.0]);
        dashboardAppointment($this->clinic, '2026-06-15 08:00:00', AppointmentStatus::NoShow, ['price' => 90.5]);

        Passport::actingAs($this->admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.month.no_show', dashboardNoShow(2, '240.50', 3, '350.25', -33));
    });

    it('devolve as faltas zeradas, com valor "0.00" e sem variação, quando nenhum dos dois meses teve falta', function (): void {
        dashboardAppointment($this->clinic, '2026-06-10 09:00:00', AppointmentStatus::Completed, ['price' => 300.0]);
        dashboardAppointment($this->clinic, '2026-05-10 09:00:00', AppointmentStatus::Cancelled, ['price' => 300.0]);

        Passport::actingAs($this->admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.month.no_show', dashboardNoShow());
    });

    it('mostra o valor das faltas só quando o plano tem o módulo financeiro, com a limitação de módulos ligada', function (PlanCode $plan, ?string $valor, ?string $valorAnterior): void {
        config(['billing.enforce_modules' => true]);
        $clinic = Clinic::factory()->subscribed($plan)->create(['timezone' => DASHBOARD_TIMEZONE]);
        $admin = dashboardMember($clinic, 'admin');
        dashboardAppointment($clinic, '2026-06-10 09:00:00', AppointmentStatus::NoShow, ['price' => 80.0]);
        dashboardAppointment($clinic, '2026-05-10 09:00:00', AppointmentStatus::NoShow, ['price' => 40.0]);

        Passport::actingAs($admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.month.no_show', dashboardNoShow(1, $valor, 1, $valorAnterior, 0));
    })->with([
        'Essencial, sem o módulo' => [PlanCode::Essencial, null, null],
        'Profissional, com o módulo' => [PlanCode::Profissional, '80.00', '40.00'],
    ]);

    it('não conta nem soma as faltas de outra clínica', function (): void {
        $outraClinica = Clinic::factory()->create(['timezone' => DASHBOARD_TIMEZONE]);
        $gerenteDaOutra = dashboardMember($outraClinica, 'admin');

        dashboardAppointment($this->clinic, '2026-06-10 09:00:00', AppointmentStatus::NoShow, ['price' => 10.0]);
        dashboardAppointment($outraClinica, '2026-06-10 09:00:00', AppointmentStatus::NoShow, ['price' => 700.0]);
        dashboardAppointment($outraClinica, '2026-06-11 09:00:00', AppointmentStatus::NoShow, ['price' => 700.0]);
        dashboardAppointment($outraClinica, '2026-05-10 09:00:00', AppointmentStatus::NoShow, ['price' => 500.0]);

        Passport::actingAs($this->admin);
        $this->getJson(DASHBOARD_URL)->assertOk()->assertJsonPath('data.month.no_show', dashboardNoShow(1, '10.00'));

        Passport::actingAs($gerenteDaOutra);
        $this->getJson(DASHBOARD_URL)->assertOk()->assertJsonPath('data.month.no_show', dashboardNoShow(2, '1400.00', 1, '500.00', 100));
    });
});

describe('GET /api/v1/dashboard — agendamentos recusados por conflito no mês', function (): void {
    it('conta uma vez a mesma tentativa repetida e à parte cada pessoa, horário ou recurso diferente', function (): void {
        $tentativa = dashboardConflictBlocked($this->clinic);
        $mesmaTentativa = [
            'actor_id' => $tentativa->actor_id,
            'resource_id' => $tentativa->resource_id,
            'requested_starts_at' => $tentativa->requested_starts_at,
        ];

        dashboardConflictBlocked($this->clinic, $mesmaTentativa);
        dashboardConflictBlocked($this->clinic, [...$mesmaTentativa, 'operation' => ConflictBlockedOperation::Update]);

        dashboardConflictBlocked($this->clinic, [...$mesmaTentativa, 'actor_id' => User::factory()->create(['clinic_id' => $this->clinic->id])->id]);
        dashboardConflictBlocked($this->clinic, [...$mesmaTentativa, 'requested_starts_at' => dashboardLocal($this->clinic, '2026-06-20 11:00:00')]);
        dashboardConflictBlocked($this->clinic, [...$mesmaTentativa, 'resource_id' => Str::uuid()->toString()]);

        $semRecurso = [...$mesmaTentativa, 'resource_id' => null];
        dashboardConflictBlocked($this->clinic, $semRecurso);
        dashboardConflictBlocked($this->clinic, $semRecurso);

        Passport::actingAs($this->admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.month.conflicts_blocked', 5);
    });

    it('conta só as recusas da clínica de quem consulta', function (): void {
        $outraClinica = Clinic::factory()->create(['timezone' => DASHBOARD_TIMEZONE]);
        $gerenteDaOutra = dashboardMember($outraClinica, 'admin');

        dashboardConflictBlocked($this->clinic);
        dashboardConflictBlocked($outraClinica);
        dashboardConflictBlocked($outraClinica);

        Passport::actingAs($this->admin);
        $this->getJson(DASHBOARD_URL)->assertOk()->assertJsonPath('data.month.conflicts_blocked', 1);

        Passport::actingAs($gerenteDaOutra);
        $this->getJson(DASHBOARD_URL)->assertOk()->assertJsonPath('data.month.conflicts_blocked', 2);
    });

    it('atribui a recusa ao mês do fuso da clínica pelo momento em que aconteceu', function (array $recusas, string $agora, int $esperado): void {
        foreach ($recusas as $momento) {
            $this->travelTo(dashboardLocal($this->clinic, $momento));
            dashboardConflictBlocked($this->clinic, ['requested_starts_at' => dashboardLocal($this->clinic, '2026-07-10 10:00:00')]);
        }

        $this->travelTo(dashboardLocal($this->clinic, $agora));
        Passport::actingAs($this->admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.month.conflicts_blocked', $esperado);
    })->with([
        'noite do último dia local, já o mês seguinte em UTC, conta no mês que termina' => [['2026-06-30 23:50:00'], '2026-06-30 23:55:00', 1],
        'primeiros minutos do dia 1º local contam no mês novo, sem a noite anterior' => [['2026-06-30 23:50:00', '2026-07-01 00:10:00'], '2026-07-01 00:20:00', 1],
    ]);
});

describe('GET /api/v1/dashboard — comparação com o período anterior', function (): void {
    it('compara a ocupação de hoje com a de ontem em pontos percentuais', function (float $horasHoje, float $horasOntem, int $taxaOntem, int $pontos): void {
        $room = Room::factory()->create(['clinic_id' => $this->clinic->id]);
        dashboardAppointment($this->clinic, '2026-06-15 08:00:00', AppointmentStatus::Confirmed, [
            'room_id' => $room->id,
            'ends_at' => dashboardLocal($this->clinic, '2026-06-15 08:00:00')->addMinutes((int) ($horasHoje * 60)),
        ]);
        dashboardAppointment($this->clinic, '2026-06-14 08:00:00', AppointmentStatus::Completed, [
            'room_id' => $room->id,
            'ends_at' => dashboardLocal($this->clinic, '2026-06-14 08:00:00')->addMinutes((int) ($horasOntem * 60)),
        ]);

        Passport::actingAs($this->admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.today.occupancy.comparison', ['date' => '2026-06-14', 'rate' => $taxaOntem, 'delta_points' => $pontos]);
    })->with([
        'hoje abaixo de ontem' => [1.5, 6, 60, -45],
    ]);

    it('não calcula a diferença de ocupação quando hoje ou ontem a clínica fechou', function (Weekday $fechado, ?int $taxaHoje, ?int $taxaOntem): void {
        dashboardCloseOn($this->clinic, $fechado);

        $room = Room::factory()->create(['clinic_id' => $this->clinic->id]);
        dashboardAppointment($this->clinic, '2026-06-15 08:00:00', AppointmentStatus::Confirmed, ['room_id' => $room->id]);
        dashboardAppointment($this->clinic, '2026-06-14 08:00:00', AppointmentStatus::Completed, ['room_id' => $room->id]);

        Passport::actingAs($this->admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.today.occupancy.rate', $taxaHoje)
            ->assertJsonPath('data.today.occupancy.comparison', ['date' => '2026-06-14', 'rate' => $taxaOntem, 'delta_points' => null]);
    })->with([
        'ontem fechado' => [Weekday::Sunday, 10, null],
        'hoje fechado' => [Weekday::Monday, null, 10],
    ]);

    it('compara os concluídos do mês até hoje com o mesmo trecho do mês anterior, no fuso da clínica', function (): void {
        dashboardAppointment($this->clinic, '2026-04-30 23:30:00', AppointmentStatus::Completed);
        dashboardAppointment($this->clinic, '2026-05-01 00:00:00', AppointmentStatus::Completed);
        dashboardAppointment($this->clinic, '2026-05-10 09:00:00', AppointmentStatus::Cancelled);
        dashboardAppointment($this->clinic, '2026-05-12 09:00:00', AppointmentStatus::NoShow, ['price' => 120.0]);
        dashboardAppointment($this->clinic, '2026-05-15 23:30:00', AppointmentStatus::Completed);
        dashboardAppointment($this->clinic, '2026-05-16 00:00:00', AppointmentStatus::Completed);

        dashboardAppointment($this->clinic, '2026-06-01 09:00:00', AppointmentStatus::Completed);
        dashboardAppointment($this->clinic, '2026-06-10 09:00:00', AppointmentStatus::Completed);
        dashboardAppointment($this->clinic, '2026-06-15 08:00:00', AppointmentStatus::Completed);
        dashboardAppointment($this->clinic, '2026-06-20 09:00:00', AppointmentStatus::Completed);

        Passport::actingAs($this->admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.month', dashboardMonth(4, 2, 50, dashboardNoShow(0, '0.00', 1, '120.00', -100)));
    });

    it('corta o mês anterior no dia local de hoje quando em UTC já é o dia seguinte', function (): void {
        $this->travelTo(dashboardLocal($this->clinic, '2026-06-15 22:30:00'));

        dashboardAppointment($this->clinic, '2026-05-15 10:00:00', AppointmentStatus::Completed);
        dashboardAppointment($this->clinic, '2026-05-16 10:00:00', AppointmentStatus::Completed);

        Passport::actingAs($this->admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.month.comparison.procedures_completed', 1);
    });

    it('limita o trecho do mês anterior ao último dia dele', function (string $agora, string $periodo, string $ultimoDiaAnterior, string $inicioDoMesCorrente): void {
        $this->travelTo(dashboardLocal($this->clinic, $agora));

        dashboardAppointment($this->clinic, $ultimoDiaAnterior, AppointmentStatus::Completed);
        dashboardAppointment($this->clinic, $inicioDoMesCorrente, AppointmentStatus::Completed);

        Passport::actingAs($this->admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.month.comparison', ['period' => $periodo, 'procedures_completed' => 1, 'delta_percent' => 0]);
    })->with([
        '31 de março contra fevereiro de 28 dias' => ['2026-03-31 12:00:00', '2026-02', '2026-02-28 23:30:00', '2026-03-01 00:30:00'],
    ]);

    it('compara janeiro com dezembro do ano anterior', function (): void {
        $this->travelTo(dashboardLocal($this->clinic, '2027-01-15 12:00:00'));

        dashboardAppointment($this->clinic, '2026-12-15 10:00:00', AppointmentStatus::Completed);
        dashboardAppointment($this->clinic, '2026-12-16 10:00:00', AppointmentStatus::Completed);

        Passport::actingAs($this->admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.month.comparison', ['period' => '2026-12', 'procedures_completed' => 1, 'delta_percent' => -100]);
    });

    it('não mistura ocupação nem concluídos de outra clínica na comparação', function (): void {
        Room::factory()->create(['clinic_id' => $this->clinic->id]);

        $outraClinica = Clinic::factory()->create(['timezone' => DASHBOARD_TIMEZONE]);
        $salaAlheia = Room::factory()->create(['clinic_id' => $outraClinica->id]);
        dashboardAppointment($outraClinica, '2026-06-14 09:00:00', AppointmentStatus::Completed, ['room_id' => $salaAlheia->id]);
        dashboardAppointment($outraClinica, '2026-05-05 09:00:00', AppointmentStatus::Completed);

        Passport::actingAs($this->admin);

        $this->getJson(DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.today.occupancy.comparison', ['date' => '2026-06-14', 'rate' => 0, 'delta_points' => 0])
            ->assertJsonPath('data.month.comparison.procedures_completed', 0);
    });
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
        'concluído' => [AppointmentStatus::Completed, false],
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

    it('identifica sala, equipamento e procedimento desativados pelo tipo correspondente', function (): void {
        $room = dashboardInactiveRoom($this->clinic);
        $equipment = Equipment::factory()->inactive()->create(['clinic_id' => $this->clinic->id]);
        $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => false]);

        EquipmentReservations::reserve(dashboardAppointment($this->clinic, '2026-06-16 08:00:00', AppointmentStatus::Pending, [
            'room_id' => $room->id,
            'procedure_id' => $procedure->id,
        ]), $equipment);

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

        EquipmentReservations::reserve(dashboardAppointment($this->clinic, '2026-06-16 08:00:00', AppointmentStatus::Pending, [
            'room_id' => $room->id,
            'procedure_id' => $procedure->id,
        ]), $equipment);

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
    it('muda só os valores em dinheiro entre o papel que alcança o financeiro e o que não alcança', function (): void {
        dashboardAppointment($this->clinic, '2026-06-15 09:00:00', AppointmentStatus::Completed, ['price' => 300.0]);
        dashboardAppointment($this->clinic, '2026-06-10 09:00:00', AppointmentStatus::NoShow, ['price' => 150.0]);
        dashboardAppointment($this->clinic, '2026-05-10 09:00:00', AppointmentStatus::NoShow, ['price' => 90.0]);

        $payloads = array_map(function (string $role): array {
            Passport::actingAs(dashboardMember($this->clinic, $role));

            return $this->getJson(DASHBOARD_URL)->assertOk()->json('data');
        }, ['admin', 'receptionist']);

        $semReceita = $payloads[0];
        $semReceita['today']['revenue'] = null;
        $semReceita['month']['no_show']['amount'] = null;
        $semReceita['month']['no_show']['comparison']['amount'] = null;

        expect($payloads[0]['today']['revenue'])->toBe(dashboardRevenue('300.00'))
            ->and($payloads[0]['month']['no_show'])->toBe(dashboardNoShow(1, '150.00', 1, '90.00', 0))
            ->and($payloads[1]['today']['revenue'])->toBeNull()
            ->and($payloads[1])->toBe($semReceita);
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

        foreach (range(1, 6) as $dia) {
            dashboardAppointment($movimentada, sprintf('2026-06-%02d 09:00:00', $dia), AppointmentStatus::NoShow);
            dashboardAppointment($movimentada, sprintf('2026-05-%02d 09:00:00', $dia), AppointmentStatus::NoShow);
        }

        foreach (range(1, 3) as $ignorado) {
            EquipmentReservations::reserve(dashboardAppointment($movimentada, '2026-06-16 08:00:00', AppointmentStatus::Pending, [
                'room_id' => dashboardInactiveRoom($movimentada)->id,
                'procedure_id' => Procedure::factory()->create(['clinic_id' => $movimentada->id, 'is_active' => false])->id,
            ]), Equipment::factory()->inactive()->create(['clinic_id' => $movimentada->id]));
        }

        dashboardWarmPermissionCache($gerente, $this->admin);

        $comVolume = dashboardQueryCount($gerente);
        $enxuta = dashboardQueryCount($this->admin);

        Passport::actingAs($gerente);
        $painel = $this->getJson(DASHBOARD_URL)->assertOk();

        expect($painel->json('data.today.total'))->toBe(12)
            ->and($painel->json('data.inactive_resources'))->toHaveCount(9)
            ->and($painel->json('data.month.no_show.count'))->toBe(6)
            ->and($painel->json('data.month.no_show.comparison.count'))->toBe(6)
            ->and($comVolume)->toBe($enxuta);
    });
});
