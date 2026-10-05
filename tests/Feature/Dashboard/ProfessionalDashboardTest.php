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
            ])
            ->and($data['month'])->toBe(['period' => '2026-06', 'procedures_completed' => 0])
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
                'today' => ['date' => '2026-06-15', 'total' => 0, 'by_status' => proDashboardCounts()],
                'upcoming' => [],
                'month' => ['period' => '2026-06', 'procedures_completed' => 0],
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
        'pendente' => [AppointmentStatus::Pending, 1],
        'confirmado' => [AppointmentStatus::Confirmed, 1],
        'em atendimento' => [AppointmentStatus::InProgress, 0],
        'concluído' => [AppointmentStatus::Completed, 0],
        'cancelado' => [AppointmentStatus::Cancelled, 0],
        'falta' => [AppointmentStatus::NoShow, 0],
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
        'primeiro instante do mês local' => ['2026-06-01 00:00:00', 1],
        'noite do último dia local, já julho em UTC' => ['2026-06-30 23:30:00', 1],
        'noite do último dia de maio local, já junho em UTC' => ['2026-05-31 23:30:00', 0],
        'primeiro instante do mês local seguinte' => ['2026-07-01 00:30:00', 0],
    ]);
});

describe('GET /api/v1/dashboard/professional — acesso', function (): void {
    it('recusa o painel a quem não atende', function (string $role): void {
        Passport::actingAs(proDashboardMember($this->clinic, $role));

        $this->getJson(PRO_DASHBOARD_URL)
            ->assertForbidden()
            ->assertJsonPath('error', true)
            ->assertJsonPath('code', 'FORBIDDEN');
    })->with(['client', 'receptionist', 'admin']);

    it('abre ao owner, que também atende, o painel com a agenda dele e não a da equipe', function (): void {
        $owner = proDashboardMember($this->clinic, 'owner');
        $doOwner = proDashboardAppointment($this->clinic, $owner, '2026-06-15 15:00:00', AppointmentStatus::Confirmed);
        proDashboardAppointment($this->clinic, $this->professional, '2026-06-15 16:00:00', AppointmentStatus::Confirmed);

        Passport::actingAs($owner);

        $data = $this->getJson(PRO_DASHBOARD_URL)->assertOk()->json('data');

        expect($data['today']['total'])->toBe(1)
            ->and(array_column($data['upcoming'], 'id'))->toBe([$doOwner->id]);
    });

    it('recusa o painel sem autenticação', function (): void {
        $this->getJson(PRO_DASHBOARD_URL)
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');
    });
});
