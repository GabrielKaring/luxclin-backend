<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\User;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function indicatorAppointment(
    string $clinicId,
    string $professionalId,
    string $startsAt,
    AppointmentStatus $status = AppointmentStatus::Pending,
    array $overrides = [],
): Appointment {
    $start = CarbonImmutable::parse($startsAt);

    return Appointment::factory()->create([
        'clinic_id' => $clinicId,
        'professional_id' => $professionalId,
        'starts_at' => $start,
        'ends_at' => $start->addHour(),
        'status' => $status,
        'cancelled_at' => $status === AppointmentStatus::Cancelled ? $start : null,
        ...$overrides,
    ]);
}

beforeEach(function (): void {
    $this->repository = app(AppointmentRepositoryInterface::class);

    $this->clinic = Clinic::factory()->create();
    $this->otherClinic = Clinic::factory()->create();

    $this->ana = User::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->bruno = User::factory()->create(['clinic_id' => $this->clinic->id]);

    $this->from = CarbonImmutable::parse('2026-09-01 00:00:00');
    $this->until = CarbonImmutable::parse('2026-10-01 00:00:00');
});

describe('contagem de agendamentos por status', function (): void {
    it('conta a clínica inteira quando nenhum profissional é informado', function (): void {
        indicatorAppointment($this->clinic->id, $this->ana->id, '2026-09-03 09:00:00', AppointmentStatus::Pending);
        indicatorAppointment($this->clinic->id, $this->ana->id, '2026-09-04 09:00:00', AppointmentStatus::Completed);
        indicatorAppointment($this->clinic->id, $this->bruno->id, '2026-09-03 09:00:00', AppointmentStatus::Pending);
        indicatorAppointment($this->clinic->id, $this->bruno->id, '2026-09-05 09:00:00', AppointmentStatus::Cancelled);

        $counts = $this->repository->countByStatusBetween($this->clinic->id, $this->from, $this->until);

        expect($counts)->toEqual(['pending' => 2, 'completed' => 1, 'cancelled' => 1]);
    });

    it('conta apenas os agendamentos do profissional informado', function (): void {
        indicatorAppointment($this->clinic->id, $this->ana->id, '2026-09-03 09:00:00', AppointmentStatus::Pending);
        indicatorAppointment($this->clinic->id, $this->ana->id, '2026-09-04 09:00:00', AppointmentStatus::Completed);
        indicatorAppointment($this->clinic->id, $this->bruno->id, '2026-09-03 09:00:00', AppointmentStatus::Pending);
        indicatorAppointment($this->clinic->id, $this->bruno->id, '2026-09-05 09:00:00', AppointmentStatus::Cancelled);

        $counts = $this->repository->countByStatusBetween($this->clinic->id, $this->from, $this->until, $this->ana->id);

        expect($counts)->toEqual(['pending' => 1, 'completed' => 1]);
    });

    it('não conta o agendamento de outra clínica atendido pelo mesmo profissional', function (): void {
        indicatorAppointment($this->clinic->id, $this->ana->id, '2026-09-03 09:00:00', AppointmentStatus::Pending);
        indicatorAppointment($this->otherClinic->id, $this->ana->id, '2026-09-10 09:00:00', AppointmentStatus::Completed);

        $counts = $this->repository->countByStatusBetween($this->clinic->id, $this->from, $this->until, $this->ana->id);

        expect($counts)->toEqual(['pending' => 1]);
    });
});

describe('próximos atendimentos em aberto do profissional', function (): void {
    it('devolve apenas os agendamentos ainda em aberto', function (): void {
        $pendente = indicatorAppointment($this->clinic->id, $this->ana->id, '2026-09-03 09:00:00', AppointmentStatus::Pending);
        $confirmado = indicatorAppointment($this->clinic->id, $this->ana->id, '2026-09-03 11:00:00', AppointmentStatus::Confirmed);
        indicatorAppointment($this->clinic->id, $this->ana->id, '2026-09-03 13:00:00', AppointmentStatus::InProgress);
        indicatorAppointment($this->clinic->id, $this->ana->id, '2026-09-03 15:00:00', AppointmentStatus::Completed);
        indicatorAppointment($this->clinic->id, $this->ana->id, '2026-09-03 17:00:00', AppointmentStatus::Cancelled);
        indicatorAppointment($this->clinic->id, $this->ana->id, '2026-09-03 19:00:00', AppointmentStatus::NoShow);

        $upcoming = $this->repository->upcomingOpenForProfessional(
            $this->clinic->id,
            $this->ana->id,
            CarbonImmutable::parse('2026-09-01 00:00:00'),
            10,
        );

        expect($upcoming->pluck('id')->all())->toBe([$pendente->id, $confirmado->id]);
    });

    it('inclui o agendamento que começa exatamente no instante consultado', function (): void {
        $agora = CarbonImmutable::parse('2026-09-03 09:00:00');
        $comecandoAgora = indicatorAppointment($this->clinic->id, $this->ana->id, '2026-09-03 09:00:00');
        indicatorAppointment($this->clinic->id, $this->ana->id, '2026-09-03 07:00:00');

        $upcoming = $this->repository->upcomingOpenForProfessional($this->clinic->id, $this->ana->id, $agora, 10);

        expect($upcoming->pluck('id')->all())->toBe([$comecandoAgora->id]);
    });

    it('devolve do mais cedo ao mais tarde e corta no limite pedido', function (): void {
        $tarde = indicatorAppointment($this->clinic->id, $this->ana->id, '2026-09-05 16:00:00');
        $cedo = indicatorAppointment($this->clinic->id, $this->ana->id, '2026-09-03 08:00:00');
        $meio = indicatorAppointment($this->clinic->id, $this->ana->id, '2026-09-04 10:00:00');

        $upcoming = $this->repository->upcomingOpenForProfessional(
            $this->clinic->id,
            $this->ana->id,
            CarbonImmutable::parse('2026-09-01 00:00:00'),
            2,
        );

        expect($upcoming->pluck('id')->all())->toBe([$cedo->id, $meio->id])
            ->and($upcoming->pluck('id')->all())->not->toContain($tarde->id);
    });

    it('não devolve agendamento de outro profissional nem de outra clínica', function (): void {
        $daAna = indicatorAppointment($this->clinic->id, $this->ana->id, '2026-09-03 09:00:00');
        indicatorAppointment($this->clinic->id, $this->bruno->id, '2026-09-02 09:00:00');
        indicatorAppointment($this->otherClinic->id, $this->ana->id, '2026-09-04 09:00:00');

        $upcoming = $this->repository->upcomingOpenForProfessional(
            $this->clinic->id,
            $this->ana->id,
            CarbonImmutable::parse('2026-09-01 00:00:00'),
            10,
        );

        expect($upcoming->pluck('id')->all())->toBe([$daAna->id]);
    });

    it('traz cliente e procedimento já carregados, com id e nome, sem consulta por agendamento', function (): void {
        $cliente = User::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Marina Alves']);
        $procedimento = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Peeling']);

        foreach (['2026-09-03 09:00:00', '2026-09-03 11:00:00', '2026-09-03 13:00:00'] as $momento) {
            indicatorAppointment($this->clinic->id, $this->ana->id, $momento, AppointmentStatus::Pending, [
                'client_id' => $cliente->id,
                'procedure_id' => $procedimento->id,
            ]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();

        $upcoming = $this->repository->upcomingOpenForProfessional(
            $this->clinic->id,
            $this->ana->id,
            CarbonImmutable::parse('2026-09-01 00:00:00'),
            10,
        );

        $nomes = $upcoming->map(fn (Appointment $appointment): array => [
            $appointment->client->name,
            $appointment->procedure->name,
        ])->all();

        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        expect($queries)->toBe(3)
            ->and($nomes)->toBe([
                ['Marina Alves', 'Peeling'],
                ['Marina Alves', 'Peeling'],
                ['Marina Alves', 'Peeling'],
            ])
            ->and(array_keys($upcoming->first()->client->getAttributes()))->toBe(['id', 'name', 'deleted_at'])
            ->and(array_keys($upcoming->first()->procedure->getAttributes()))->toBe(['id', 'name', 'deleted_at']);
    });
});
