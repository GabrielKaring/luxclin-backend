<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\User;
use App\Repositories\Contracts\PrivacyAuditRepositoryInterface;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Facades\CauserResolver;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const ACTIVITY_URL = '/api/v1/dashboard/activity';
const ACTIVITY_NOW = '2026-09-25 12:00:00';

function activityMember(Clinic $clinic, string $role, array $attributes = []): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, ...$attributes]);
    $user->assignRole($role);

    return $user;
}

function activityMinutesAgo(int $minutes): CarbonImmutable
{
    return CarbonImmutable::parse(ACTIVITY_NOW)->subMinutes($minutes);
}

function activityAt(CarbonImmutable $moment, ?User $causer, Closure $action): mixed
{
    test()->travelTo($moment);
    CauserResolver::setCauser($causer);

    $result = $action();

    CauserResolver::setCauser(null);
    test()->travelTo(CarbonImmutable::parse(ACTIVITY_NOW));

    return $result;
}

function activityAppointment(Clinic $clinic, ?CarbonImmutable $createdAt = null, array $attributes = [], ?User $causer = null): Appointment
{
    return activityAt(
        $createdAt ?? CarbonImmutable::parse(ACTIVITY_NOW)->subDays(30),
        $causer,
        fn (): Appointment => Appointment::factory()->create([
            'clinic_id' => $clinic->id,
            'client_id' => User::factory()->create(['clinic_id' => $clinic->id]),
            'procedure_id' => Procedure::factory()->create(['clinic_id' => $clinic->id]),
            ...$attributes,
        ]),
    );
}

function activityFeed(User $actor, string $query = ''): array
{
    Passport::actingAs($actor);

    return test()->getJson(ACTIVITY_URL.$query)->assertOk()->json('data');
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse(ACTIVITY_NOW));
    $this->clinic = Clinic::factory()->create();
    $this->admin = activityMember($this->clinic, 'admin');
});

describe('GET /api/v1/dashboard/activity', function (): void {
    it('mostra só os eventos de agendamentos da clínica do ator', function (): void {
        $own = activityAppointment($this->clinic, activityMinutesAgo(60));
        $otherClinic = Clinic::factory()->create();
        activityAppointment($otherClinic, activityMinutesAgo(10));
        activityAppointment($otherClinic, activityMinutesAgo(5));

        $feed = activityFeed($this->admin);

        expect(array_column(array_column($feed, 'appointment'), 'id'))->toBe([$own->id]);
    });

    it('deriva a ação do evento do agendamento', function (AppointmentStatus $initial, array $changes, ?string $expected): void {
        $appointment = activityAppointment($this->clinic, attributes: [
            'status' => $initial,
            'starts_at' => '2026-10-01 13:00:00',
            'ends_at' => '2026-10-01 14:00:00',
        ]);

        activityAt(activityMinutesAgo(30), null, fn () => $appointment->update($changes));

        expect(array_column(activityFeed($this->admin), 'action'))
            ->toBe($expected === null ? [] : [$expected]);
    })->with([
        'só o horário mudou' => [AppointmentStatus::Pending, ['starts_at' => '2026-10-02 13:00:00', 'ends_at' => '2026-10-02 14:00:00'], 'rescheduled'],
        'confirmado' => [AppointmentStatus::Pending, ['status' => AppointmentStatus::Confirmed], 'confirmed'],
        'em atendimento' => [AppointmentStatus::Confirmed, ['status' => AppointmentStatus::InProgress], 'checked_in'],
        'concluído' => [AppointmentStatus::InProgress, ['status' => AppointmentStatus::Completed], 'completed'],
        'cancelado estando confirmado' => [AppointmentStatus::Confirmed, ['status' => AppointmentStatus::Cancelled, 'cancelled_at' => ACTIVITY_NOW], 'cancelled'],
        'falta' => [AppointmentStatus::Confirmed, ['status' => AppointmentStatus::NoShow], 'no_show'],
        'status e horário juntos' => [AppointmentStatus::Pending, ['status' => AppointmentStatus::Confirmed, 'starts_at' => '2026-10-02 13:00:00', 'ends_at' => '2026-10-02 14:00:00'], 'confirmed'],
        'confirmado reagendado volta a pendente' => [AppointmentStatus::Confirmed, ['status' => AppointmentStatus::Pending, 'starts_at' => '2026-10-02 13:00:00', 'ends_at' => '2026-10-02 14:00:00'], 'rescheduled'],
        'volta a pendente para revisão' => [AppointmentStatus::Confirmed, ['status' => AppointmentStatus::Pending, 'review_reason' => 'Sala em manutenção'], null],
        'edição sem status nem horário' => [AppointmentStatus::Pending, ['price' => 999.00, 'notes' => 'Trazer exames'], null],
    ]);

    it('marca o agendamento recém-criado como created', function (): void {
        activityAppointment($this->clinic, activityMinutesAgo(30));

        expect(array_column(activityFeed($this->admin), 'action'))->toBe(['created']);
    });

    it('identifica o autor como sistema, cliente ou equipe, mantendo o nome de quem foi excluído', function (): void {
        $client = activityMember($this->clinic, 'client', ['name' => 'Carla Cliente']);
        $professional = activityMember($this->clinic, 'professional', ['name' => 'Paula Profissional']);
        $departed = activityMember($this->clinic, 'receptionist', ['name' => 'Rita Recepção']);

        activityAppointment($this->clinic, activityMinutesAgo(40));
        activityAppointment($this->clinic, activityMinutesAgo(30), causer: $client);
        activityAppointment($this->clinic, activityMinutesAgo(20), causer: $professional);
        activityAppointment($this->clinic, activityMinutesAgo(10), causer: $departed);
        $departed->delete();

        expect(array_column(activityFeed($this->admin), 'actor'))->toBe([
            ['kind' => 'staff', 'name' => 'Rita Recepção'],
            ['kind' => 'staff', 'name' => 'Paula Profissional'],
            ['kind' => 'client', 'name' => 'Carla Cliente'],
            ['kind' => 'system', 'name' => null],
        ]);
    });

    it('usa os nomes atuais do cliente e do procedimento, mesmo com o procedimento excluído', function (): void {
        $appointment = activityAppointment($this->clinic, activityMinutesAgo(30));
        $appointment->client->update(['name' => 'Nome Novo']);
        $procedureName = $appointment->procedure->name;
        $appointment->procedure->delete();

        $item = activityFeed($this->admin)[0]['appointment'];

        expect($item['client_name'])->toBe('Nome Novo')
            ->and($item['procedure_name'])->toBe($procedureName);
    });

    it('devolve o item com exatamente os campos do contrato, sem as properties do log', function (): void {
        $staff = activityMember($this->clinic, 'receptionist', ['name' => 'Ana Lima']);
        $appointment = activityAppointment($this->clinic, attributes: [
            'starts_at' => '2026-10-01 13:00:00',
            'ends_at' => '2026-10-01 14:00:00',
        ]);
        $appointment->client->update(['name' => 'Maria Silva']);
        $appointment->procedure->update(['name' => 'Limpeza de pele']);

        activityAt(activityMinutesAgo(60), $staff, fn () => $appointment->update(['status' => AppointmentStatus::Confirmed]));
        $activityId = Activity::query()->where('subject_id', $appointment->id)->where('event', 'updated')->value('id');

        Passport::actingAs($this->admin);

        $this->getJson(ACTIVITY_URL)->assertOk()->assertExactJson(['data' => [[
            'id' => $activityId,
            'occurred_at' => '2026-09-25T11:00:00.000000Z',
            'actor' => ['kind' => 'staff', 'name' => 'Ana Lima'],
            'action' => 'confirmed',
            'appointment' => [
                'id' => $appointment->id,
                'starts_at' => '2026-10-01T13:00:00.000000Z',
                'client_name' => 'Maria Silva',
                'procedure_name' => 'Limpeza de pele',
            ],
        ]]]);
    });

    it('mantém o feed igual depois que o motivo de cancelamento do titular é expurgado', function (): void {
        $appointment = activityAppointment($this->clinic, activityMinutesAgo(60), ['status' => AppointmentStatus::Confirmed]);
        activityAt(activityMinutesAgo(30), null, fn () => $appointment->update([
            'status' => AppointmentStatus::Cancelled,
            'cancelled_at' => ACTIVITY_NOW,
            'cancellation_reason' => 'Cliente internada',
        ]));
        $before = activityFeed($this->admin);

        app(PrivacyAuditRepositoryInterface::class)->expungeSubjectPii($appointment->client);

        expect(Activity::query()->where('subject_id', $appointment->id)->where('event', 'updated')->sole()->properties['attributes'])->not->toHaveKey('cancellation_reason')
            ->and(array_column($before, 'action'))->toBe(['cancelled', 'created'])
            ->and(activityFeed($this->admin))->toBe($before);
    });

    it('considera só os últimos 7 dias', function (): void {
        $inside = activityAppointment($this->clinic, activityMinutesAgo(7 * 24 * 60 - 1));
        activityAppointment($this->clinic, activityMinutesAgo(7 * 24 * 60 + 1));

        expect(array_column(array_column(activityFeed($this->admin), 'appointment'), 'id'))->toBe([$inside->id]);
    });

    it('deixa de fora os eventos de agendamento excluído', function (): void {
        $kept = activityAppointment($this->clinic, activityMinutesAgo(60));
        activityAppointment($this->clinic, activityMinutesAgo(30))->delete();

        expect(array_column(array_column(activityFeed($this->admin), 'appointment'), 'id'))->toBe([$kept->id]);
    });

    it('ordena do evento mais recente para o mais antigo', function (): void {
        $middle = activityAppointment($this->clinic, activityMinutesAgo(20));
        $oldest = activityAppointment($this->clinic, activityMinutesAgo(90));
        $newest = activityAppointment($this->clinic, activityMinutesAgo(5));

        expect(array_column(array_column(activityFeed($this->admin), 'appointment'), 'id'))
            ->toBe([$newest->id, $middle->id, $oldest->id]);
    });

    it('limita a quantidade de itens, com 10 quando o limit vem ausente ou vazio', function (string $query, int $expected): void {
        foreach (range(1, 11) as $minutes) {
            activityAppointment($this->clinic, activityMinutesAgo($minutes));
        }

        expect(activityFeed($this->admin, $query))->toHaveCount($expected);
    })->with([
        'ausente' => ['', 10],
        'vazio' => ['?limit=', 10],
        'explícito' => ['?limit=3', 3],
    ]);

    it('não deixa evento fora do feed consumir vaga do limit', function (): void {
        $older = activityAppointment($this->clinic, activityMinutesAgo(60));
        $newer = activityAppointment($this->clinic, activityMinutesAgo(50));

        foreach ([40, 30, 20] as $minutes) {
            activityAt(activityMinutesAgo($minutes), null, fn () => $newer->update(['price' => 100 + $minutes]));
        }

        expect(array_column(array_column(activityFeed($this->admin, '?limit=2'), 'appointment'), 'id'))
            ->toBe([$newer->id, $older->id]);
    });

    it('recusa limit fora da faixa de 1 a 20', function (string $limit): void {
        Passport::actingAs($this->admin);

        $this->getJson(ACTIVITY_URL.'?limit='.$limit)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['details' => ['limit']]);
    })->with(['0', '21', 'abc']);

    it('carrega os papéis dos autores sem uma consulta por autor', function (): void {
        $countQueries = function (): int {
            Passport::actingAs($this->admin);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson(ACTIVITY_URL)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        activityAppointment($this->clinic, activityMinutesAgo(60), causer: activityMember($this->clinic, 'receptionist'));
        $countQueries();
        $baseline = $countQueries();

        foreach ([50, 40, 30] as $minutes) {
            activityAppointment($this->clinic, activityMinutesAgo($minutes), causer: activityMember($this->clinic, 'professional'));
        }

        expect($countQueries())->toBe($baseline);
    });

    it('libera o feed para quem administra a operação da clínica', function (string $role): void {
        Passport::actingAs(activityMember($this->clinic, $role));

        $this->getJson(ACTIVITY_URL)->assertOk();
    })->with(['admin', 'owner', 'receptionist']);

    it('recusa o feed a quem não administra a operação da clínica', function (string $role): void {
        Passport::actingAs(activityMember($this->clinic, $role));

        $this->getJson(ACTIVITY_URL)
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');
    })->with(['professional', 'client']);

    it('recusa o feed sem autenticação', function (): void {
        $this->getJson(ACTIVITY_URL)
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');
    });
});
