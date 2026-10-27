<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\CommissionStatus;
use App\Enums\PlanCode;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Commission;
use App\Models\Procedure;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const PRO_DASHBOARD_URL = '/api/v1/dashboard/professional';
const PRO_DASHBOARD_TIMEZONE = 'America/Sao_Paulo';
const PRO_DASHBOARD_LOCAL_NOON = '2026-06-15 12:00:00';

function proDashboardMember(Clinic $clinic, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id]);
    $user->assignRole($role);

    return $user;
}

function proDashboardLocal(Clinic $clinic, string $moment): CarbonImmutable
{
    return CarbonImmutable::parse($moment, $clinic->timezone)->utc();
}

function proDashboardAppointment(
    Clinic $clinic,
    User $professional,
    string $localMoment,
    AppointmentStatus $status = AppointmentStatus::Pending,
    array $overrides = [],
): Appointment {
    $startsAt = proDashboardLocal($clinic, $localMoment);

    return Appointment::factory()->create([
        'clinic_id' => $clinic->id,
        'professional_id' => $professional->id,
        'client_id' => User::factory()->create(['clinic_id' => $clinic->id]),
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $clinic->id]),
        'status' => $status,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addHour(),
        'cancelled_at' => $status === AppointmentStatus::Cancelled ? $startsAt : null,
        ...$overrides,
    ]);
}

function proDashboardCommission(
    Clinic $clinic,
    User $professional,
    string $localMoment,
    string $amount,
    CommissionStatus $status = CommissionStatus::Open,
): Commission {
    $appointment = proDashboardAppointment($clinic, $professional, $localMoment, AppointmentStatus::Completed);

    return Commission::factory()->create([
        'clinic_id' => $clinic->id,
        'appointment_id' => $appointment->id,
        'professional_id' => $professional->id,
        'procedure_id' => $appointment->procedure_id,
        'amount' => $amount,
        'period' => proDashboardLocal($clinic, $localMoment)->setTimezone($clinic->timezone)->format('Y-m'),
        'status' => $status,
        'paid_at' => $status === CommissionStatus::Paid ? now() : null,
    ]);
}

function proDashboardCounts(array $overrides = []): array
{
    return [...array_fill_keys(AppointmentStatus::values(), 0), ...$overrides];
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create(['timezone' => PRO_DASHBOARD_TIMEZONE]);
    $this->professional = proDashboardMember($this->clinic, 'professional');

    $this->travelTo(proDashboardLocal($this->clinic, PRO_DASHBOARD_LOCAL_NOON));
});

describe('GET /api/v1/dashboard/professional', function (): void {
    it('devolve os três blocos do painel com o próximo atendimento detalhado', function (): void {
        $appointment = proDashboardAppointment($this->clinic, $this->professional, '2026-06-15 15:00:00', AppointmentStatus::Confirmed);

        Passport::actingAs($this->professional);

        $data = $this->getJson(PRO_DASHBOARD_URL)->assertOk()->json('data');

        expect(array_keys($data))->toEqualCanonicalizing(['today', 'upcoming', 'month'])
            ->and($data['today'])->toBe([
                'date' => '2026-06-15',
                'total' => 1,
                'by_status' => proDashboardCounts(['confirmed' => 1]),
                'commission_amount' => '0.00',
            ])
            ->and($data['month'])->toBe(['period' => '2026-06', 'procedures_completed' => 0, 'commission_amount' => '0.00'])
            ->and($data['upcoming'])->toHaveCount(1);

        $next = $data['upcoming'][0];

        expect(array_keys($next))->toEqualCanonicalizing(['id', 'starts_at', 'ends_at', 'status', 'client', 'procedure'])
            ->and($next['id'])->toBe($appointment->id)
            ->and($next['status'])->toBe('confirmed')
            ->and($next['client'])->toBe(['id' => $appointment->client_id, 'name' => $appointment->client->name])
            ->and($next['procedure'])->toBe(['id' => $appointment->procedure_id, 'name' => $appointment->procedure->name])
            ->and($next['starts_at'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/')
            ->and(CarbonImmutable::parse($next['starts_at'])->eq($appointment->starts_at))->toBeTrue()
            ->and(CarbonImmutable::parse($next['ends_at'])->eq($appointment->ends_at))->toBeTrue();
    });

    it('soma no total do dia todos os status, inclusive cancelado e falta, e zera os sem ocorrência', function (): void {
        proDashboardAppointment($this->clinic, $this->professional, '2026-06-15 07:00:00', AppointmentStatus::Pending);
        proDashboardAppointment($this->clinic, $this->professional, '2026-06-15 08:00:00', AppointmentStatus::InProgress);
        proDashboardAppointment($this->clinic, $this->professional, '2026-06-15 09:00:00', AppointmentStatus::Completed);
        proDashboardAppointment($this->clinic, $this->professional, '2026-06-15 10:00:00', AppointmentStatus::Completed);
        proDashboardAppointment($this->clinic, $this->professional, '2026-06-15 11:00:00', AppointmentStatus::Cancelled);
        proDashboardAppointment($this->clinic, $this->professional, '2026-06-15 11:00:00', AppointmentStatus::NoShow);

        Passport::actingAs($this->professional);

        $this->getJson(PRO_DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.today.total', 6)
            ->assertJsonPath('data.today.by_status', proDashboardCounts([
                'pending' => 1,
                'in_progress' => 1,
                'completed' => 2,
                'cancelled' => 1,
                'no_show' => 1,
            ]))
            ->assertJsonPath('data.month.procedures_completed', 2);
    });

    it('ignora o agendamento de outro profissional da mesma clínica', function (): void {
        $colega = proDashboardMember($this->clinic, 'professional');

        proDashboardAppointment($this->clinic, $colega, '2026-06-15 09:00:00', AppointmentStatus::Completed);
        proDashboardAppointment($this->clinic, $colega, '2026-06-15 16:00:00', AppointmentStatus::Pending);

        Passport::actingAs($this->professional);

        $this->getJson(PRO_DASHBOARD_URL)
            ->assertOk()
            ->assertExactJson(['data' => [
                'today' => ['date' => '2026-06-15', 'total' => 0, 'by_status' => proDashboardCounts(), 'commission_amount' => '0.00'],
                'upcoming' => [],
                'month' => ['period' => '2026-06', 'procedures_completed' => 0, 'commission_amount' => '0.00'],
            ]]);
    });

    it('ignora o agendamento de outra clínica feito com o mesmo professional_id', function (): void {
        $outraClinica = Clinic::factory()->create(['timezone' => PRO_DASHBOARD_TIMEZONE]);

        proDashboardAppointment($outraClinica, $this->professional, '2026-06-15 09:00:00', AppointmentStatus::Completed);
        proDashboardAppointment($outraClinica, $this->professional, '2026-06-15 16:00:00', AppointmentStatus::Pending);

        Passport::actingAs($this->professional);

        $this->getJson(PRO_DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.today.total', 0)
            ->assertJsonPath('data.upcoming', [])
            ->assertJsonPath('data.month.procedures_completed', 0);
    });
});

describe('GET /api/v1/dashboard/professional — próximos atendimentos', function (): void {
    it('lista do mais cedo ao mais tarde no máximo cinco, incluindo o que começa no instante consultado', function (): void {
        proDashboardAppointment($this->clinic, $this->professional, '2026-06-15 10:00:00');

        $pelaFrente = collect(range(0, 6))->map(fn (int $horas): Appointment => proDashboardAppointment(
            $this->clinic,
            $this->professional,
            CarbonImmutable::parse(PRO_DASHBOARD_LOCAL_NOON)->addHours($horas)->format('Y-m-d H:i:s'),
        ));

        Passport::actingAs($this->professional);

        $ids = $this->getJson(PRO_DASHBOARD_URL)->assertOk()->json('data.upcoming.*.id');

        expect($ids)->toBe($pelaFrente->take(5)->pluck('id')->all());
    });

    it('lista apenas o atendimento em aberto', function (AppointmentStatus $status, int $esperado): void {
        proDashboardAppointment($this->clinic, $this->professional, '2026-06-15 16:00:00', $status);

        Passport::actingAs($this->professional);

        $this->getJson(PRO_DASHBOARD_URL)
            ->assertOk()
            ->assertJsonCount($esperado, 'data.upcoming');
    })->with([
        'confirmado' => [AppointmentStatus::Confirmed, 1],
        'em atendimento' => [AppointmentStatus::InProgress, 0],
    ]);

    it('mostra o atendimento de amanhã quando o dia local já acabou, sem contá-lo no dia de hoje', function (): void {
        $this->travelTo(proDashboardLocal($this->clinic, '2026-06-15 22:00:00'));

        proDashboardAppointment($this->clinic, $this->professional, '2026-06-15 22:30:00');
        $amanha = proDashboardAppointment($this->clinic, $this->professional, '2026-06-16 09:00:00');

        Passport::actingAs($this->professional);

        $this->getJson(PRO_DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.today.date', '2026-06-15')
            ->assertJsonPath('data.today.total', 1)
            ->assertJsonCount(2, 'data.upcoming')
            ->assertJsonPath('data.upcoming.1.id', $amanha->id);
    });

    it('devolve cliente e procedimento nulos, com as chaves presentes, quando foram removidos depois do agendamento', function (): void {
        $appointment = proDashboardAppointment($this->clinic, $this->professional, '2026-06-15 16:00:00');
        $appointment->client->delete();
        $appointment->procedure->delete();

        Passport::actingAs($this->professional);

        $this->getJson(PRO_DASHBOARD_URL)
            ->assertOk()
            ->assertJsonCount(1, 'data.upcoming')
            ->assertJsonPath('data.upcoming.0.id', $appointment->id)
            ->assertJsonPath('data.upcoming.0.client', null)
            ->assertJsonPath('data.upcoming.0.procedure', null)
            ->assertJsonStructure(['data' => ['upcoming' => [['client', 'procedure']]]]);
    });
});

describe('GET /api/v1/dashboard/professional — bloco do mês', function (): void {
    it('atribui o atendimento concluído ao mês do fuso da clínica', function (string $localMoment, int $esperado): void {
        proDashboardAppointment($this->clinic, $this->professional, $localMoment, AppointmentStatus::Completed);

        Passport::actingAs($this->professional);

        $this->getJson(PRO_DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.month.period', '2026-06')
            ->assertJsonPath('data.month.procedures_completed', $esperado);
    })->with([
        'noite do último dia local, já julho em UTC' => ['2026-06-30 23:30:00', 1],
    ]);
});

describe('GET /api/v1/dashboard/professional — acesso', function (): void {
    it('abre ao owner, que também atende, o painel com a agenda dele e não a da equipe', function (): void {
        $owner = proDashboardMember($this->clinic, 'owner');
        $doOwner = proDashboardAppointment($this->clinic, $owner, '2026-06-15 15:00:00', AppointmentStatus::Confirmed);
        proDashboardAppointment($this->clinic, $this->professional, '2026-06-15 16:00:00', AppointmentStatus::Confirmed);

        Passport::actingAs($owner);

        $data = $this->getJson(PRO_DASHBOARD_URL)->assertOk()->json('data');

        expect($data['today']['total'])->toBe(1)
            ->and(array_column($data['upcoming'], 'id'))->toBe([$doOwner->id]);
    });
});

describe('GET /api/v1/dashboard/professional — comissão do dia', function (): void {
    it('soma as comissões abertas e pagas da profissional no dia, em string com duas casas', function (): void {
        proDashboardCommission($this->clinic, $this->professional, '2026-06-15 09:00:00', '99.90', CommissionStatus::Open);
        proDashboardCommission($this->clinic, $this->professional, '2026-06-15 10:00:00', '50.10', CommissionStatus::Paid);

        Passport::actingAs($this->professional);

        $this->getJson(PRO_DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.today.commission_amount', '150.00');
    });

    it('conta a comissão pelo dia de início do atendimento no fuso da clínica', function (string $localMoment, string $esperado): void {
        proDashboardCommission($this->clinic, $this->professional, $localMoment, '10.00');

        Passport::actingAs($this->professional);

        $this->getJson(PRO_DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.today.commission_amount', $esperado);
    })->with([
        'último segundo de ontem, já hoje em UTC' => ['2026-06-14 23:59:59', '0.00'],
        'meia-noite de hoje' => ['2026-06-15 00:00:00', '10.00'],
        'último segundo de hoje, já amanhã em UTC' => ['2026-06-15 23:59:59', '10.00'],
        'meia-noite de amanhã' => ['2026-06-16 00:00:00', '0.00'],
    ]);

    it('não soma a comissão de colega da mesma clínica', function (): void {
        $colega = proDashboardMember($this->clinic, 'professional');

        proDashboardCommission($this->clinic, $this->professional, '2026-06-15 09:00:00', '10.00');
        proDashboardCommission($this->clinic, $colega, '2026-06-15 09:00:00', '70.00');

        Passport::actingAs($this->professional);

        $this->getJson(PRO_DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.today.commission_amount', '10.00');
    });

    it('não soma a comissão de outra clínica gravada com o mesmo professional_id', function (): void {
        $outraClinica = Clinic::factory()->create(['timezone' => PRO_DASHBOARD_TIMEZONE]);

        proDashboardCommission($this->clinic, $this->professional, '2026-06-15 09:00:00', '10.00');
        proDashboardCommission($outraClinica, $this->professional, '2026-06-15 10:00:00', '70.00');

        Passport::actingAs($this->professional);

        $this->getJson(PRO_DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.today.commission_amount', '10.00');
    });

    it('devolve a comissão do dia e a do mês nulas, com as chaves presentes, quando a clínica não usa comissão', function (): void {
        $this->clinic->update(['uses_commission' => false]);
        proDashboardCommission($this->clinic, $this->professional, '2026-06-15 09:00:00', '10.00');

        Passport::actingAs($this->professional);

        $data = $this->getJson(PRO_DASHBOARD_URL)->assertOk()->json('data');

        expect($data['today'])->toHaveKey('commission_amount')
            ->and($data['today']['commission_amount'])->toBeNull()
            ->and($data['month'])->toHaveKey('commission_amount')
            ->and($data['month']['commission_amount'])->toBeNull();
    });

    it('mostra a comissão do dia e a do mês só quando o plano tem o módulo financeiro, com a limitação de módulos ligada', function (PlanCode $plan, ?string $doDia, ?string $doMes): void {
        config(['billing.enforce_modules' => true]);
        $clinic = Clinic::factory()->subscribed($plan)->create(['timezone' => PRO_DASHBOARD_TIMEZONE, 'uses_commission' => true]);
        $professional = proDashboardMember($clinic, 'professional');
        proDashboardCommission($clinic, $professional, '2026-06-15 09:00:00', '10.00');
        proDashboardCommission($clinic, $professional, '2026-06-03 09:00:00', '5.00');

        Passport::actingAs($professional);

        $data = $this->getJson(PRO_DASHBOARD_URL)->assertOk()->json('data');

        expect($data['today'])->toHaveKey('commission_amount')
            ->and($data['today']['commission_amount'])->toBe($doDia)
            ->and($data['month'])->toHaveKey('commission_amount')
            ->and($data['month']['commission_amount'])->toBe($doMes);
    })->with([
        'Essencial, sem o módulo' => [PlanCode::Essencial, null, null],
        'Profissional, com o módulo' => [PlanCode::Profissional, '10.00', '15.00'],
    ]);

    it('devolve a comissão nula sem a permissão de ver a própria comissão, mantendo o resto do painel', function (): void {
        proDashboardCommission($this->clinic, $this->professional, '2026-06-15 09:00:00', '10.00');
        proDashboardAppointment($this->clinic, $this->professional, '2026-06-15 15:00:00', AppointmentStatus::Confirmed);
        Role::query()->where('clinic_id', $this->clinic->id)->where('name', 'professional')->sole()
            ->revokePermissionTo('financial.view-own-commissions');

        Passport::actingAs($this->professional->fresh());

        $data = $this->getJson(PRO_DASHBOARD_URL)->assertOk()->json('data');

        expect($data['today'])->toBe([
            'date' => '2026-06-15',
            'total' => 2,
            'by_status' => proDashboardCounts(['completed' => 1, 'confirmed' => 1]),
            'commission_amount' => null,
        ])
            ->and($data['month'])->toBe(['period' => '2026-06', 'procedures_completed' => 1, 'commission_amount' => null])
            ->and($data['upcoming'])->toHaveCount(1);
    });
});

describe('GET /api/v1/dashboard/professional — comissão do mês', function (): void {
    it('soma no mês as comissões abertas e pagas da profissional no período, com o mesmo total do extrato', function (): void {
        $colega = proDashboardMember($this->clinic, 'professional');

        proDashboardCommission($this->clinic, $this->professional, '2026-06-01 00:00:00', '99.90', CommissionStatus::Open);
        proDashboardCommission($this->clinic, $this->professional, '2026-06-10 09:00:00', '50.10', CommissionStatus::Paid);
        proDashboardCommission($this->clinic, $this->professional, '2026-05-31 22:00:00', '30.00', CommissionStatus::Paid);
        proDashboardCommission($this->clinic, $colega, '2026-06-10 09:00:00', '70.00');

        Passport::actingAs($this->professional);

        $this->getJson(PRO_DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.month.commission_amount', '150.00');

        $totalDoExtrato = $this->getJson('/api/v1/commissions?period=2026-06')->assertOk()->json('meta.total_amount');

        expect(number_format((float) $totalDoExtrato, 2, '.', ''))->toBe('150.00');
    });

    it('não soma no mês a comissão de outra clínica gravada com o mesmo professional_id', function (): void {
        $outraClinica = Clinic::factory()->create(['timezone' => PRO_DASHBOARD_TIMEZONE]);

        proDashboardCommission($this->clinic, $this->professional, '2026-06-02 09:00:00', '10.00');
        proDashboardCommission($outraClinica, $this->professional, '2026-06-02 10:00:00', '70.00');

        Passport::actingAs($this->professional);

        $this->getJson(PRO_DASHBOARD_URL)
            ->assertOk()
            ->assertJsonPath('data.month.commission_amount', '10.00');
    });
});
