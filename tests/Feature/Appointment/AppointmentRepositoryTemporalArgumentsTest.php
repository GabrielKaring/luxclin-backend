<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\User;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function temporalAppointment(
    string $clinicId,
    string $professionalId,
    string $procedureId,
    string $startsAt,
    AppointmentStatus $status,
    float $price,
): Appointment {
    $start = CarbonImmutable::parse($startsAt);

    return Appointment::factory()->create([
        'clinic_id' => $clinicId,
        'professional_id' => $professionalId,
        'procedure_id' => $procedureId,
        'starts_at' => $start,
        'ends_at' => $start->addHour(),
        'status' => $status,
        'price' => $price,
        'cancelled_at' => $status === AppointmentStatus::Cancelled ? $start : null,
    ]);
}

beforeEach(function (): void {
    $this->repository = app(AppointmentRepositoryInterface::class);

    $this->clinic = Clinic::factory()->create();
    $this->professional = User::factory()->create(['clinic_id' => $this->clinic->id]);

    $this->cleaning = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Limpeza de Pele']);
    $this->peeling = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Peeling']);

    $this->completedMorning = temporalAppointment(
        $this->clinic->id, $this->professional->id, $this->cleaning->id,
        '2026-05-10 09:00:00', AppointmentStatus::Completed, 100.00,
    );

    $this->completedNoon = temporalAppointment(
        $this->clinic->id, $this->professional->id, $this->peeling->id,
        '2026-05-10 11:00:00', AppointmentStatus::Completed, 50.00,
    );

    $this->completedLate = temporalAppointment(
        $this->clinic->id, $this->professional->id, $this->cleaning->id,
        '2026-05-21 14:00:00', AppointmentStatus::Completed, 200.00,
    );

    $this->pending = temporalAppointment(
        $this->clinic->id, $this->professional->id, $this->cleaning->id,
        '2026-05-15 09:00:00', AppointmentStatus::Pending, 999.00,
    );

    $this->cancelled = temporalAppointment(
        $this->clinic->id, $this->professional->id, $this->cleaning->id,
        '2026-05-15 11:00:00', AppointmentStatus::Cancelled, 999.00,
    );

    $this->nextMonth = temporalAppointment(
        $this->clinic->id, $this->professional->id, $this->cleaning->id,
        '2026-06-02 09:00:00', AppointmentStatus::Completed, 777.00,
    );

    $otherClinic = Clinic::factory()->create();

    $this->otherClinicAppointment = temporalAppointment(
        $otherClinic->id,
        User::factory()->create(['clinic_id' => $otherClinic->id])->id,
        Procedure::factory()->create(['clinic_id' => $otherClinic->id, 'name' => 'Limpeza de Pele'])->id,
        '2026-05-10 09:00:00', AppointmentStatus::Completed, 5000.00,
    );
});

// ─── Consultas de agenda com instantes imutáveis ─────────────────────────────

it('acusa conflito de horário quando o intervalo é informado como CarbonImmutable', function (): void {
    $conflicts = $this->repository->hasOverlap(
        $this->clinic->id,
        'professional_id',
        $this->professional->id,
        CarbonImmutable::parse('2026-05-10 09:30:00'),
        CarbonImmutable::parse('2026-05-10 10:30:00'),
    );

    expect($conflicts)->toBeTrue();
});

it('não acusa conflito para intervalo adjacente informado como CarbonImmutable', function (): void {
    $conflicts = $this->repository->hasOverlap(
        $this->clinic->id,
        'professional_id',
        $this->professional->id,
        CarbonImmutable::parse('2026-05-10 10:00:00'),
        CarbonImmutable::parse('2026-05-10 11:00:00'),
    );

    expect($conflicts)->toBeFalse();
});

it('lista a agenda de um intervalo informado como CarbonImmutable', function (): void {
    $found = $this->repository->listForRange(
        $this->clinic->id,
        CarbonImmutable::parse('2026-05-10 00:00:00'),
        CarbonImmutable::parse('2026-05-11 00:00:00'),
    );

    expect($found->pluck('id')->all())->toBe([$this->completedMorning->id, $this->completedNoon->id]);
});

it('devolve apenas os que ocupam a agenda em um intervalo informado como CarbonImmutable', function (): void {
    $found = $this->repository->activeBetween(
        $this->clinic->id,
        CarbonImmutable::parse('2026-05-15 00:00:00'),
        CarbonImmutable::parse('2026-05-16 00:00:00'),
    );

    expect($found->pluck('id')->all())->toBe([$this->pending->id]);
});

it('devolve os agendamentos em aberto após um instante informado como CarbonImmutable', function (): void {
    $found = $this->repository->openStartingAfter(
        $this->clinic->id,
        CarbonImmutable::parse('2026-05-14 00:00:00'),
    );

    expect($found->pluck('id')->all())->toBe([$this->pending->id]);
});

// ─── Somadores do painel financeiro com instantes imutáveis ──────────────────

it('soma o faturamento do período informado como CarbonImmutable', function (): void {
    $total = $this->repository->sumCompletedPriceBetween(
        $this->clinic->id,
        CarbonImmutable::parse('2026-05-01 00:00:00'),
        CarbonImmutable::parse('2026-06-01 00:00:00'),
    );

    expect($total)->toBe(350.0);
});

it('soma o faturamento por dia do período informado como CarbonImmutable', function (): void {
    $byDay = $this->repository->sumCompletedPriceByDayBetween(
        $this->clinic->id,
        CarbonImmutable::parse('2026-05-01 00:00:00'),
        CarbonImmutable::parse('2026-06-01 00:00:00'),
        'UTC',
    );

    expect($byDay)->toBe(['2026-05-10' => 150.0, '2026-05-21' => 200.0]);
});

it('pede a ordem cronológica do faturamento diário ao banco, sem depender do plano', function (): void {
    DB::flushQueryLog();
    DB::enableQueryLog();

    $byDay = $this->repository->sumCompletedPriceByDayBetween(
        $this->clinic->id,
        CarbonImmutable::parse('2026-05-01 00:00:00'),
        CarbonImmutable::parse('2026-06-01 00:00:00'),
        'UTC',
    );

    $sql = DB::getQueryLog()[0]['query'] ?? '';
    DB::disableQueryLog();

    // O agrupamento do Postgres não promete ordem: sem ORDER BY explícito, a
    // série chega embaralhada quando o plano muda, e o resultado passa a
    // depender do volume de dados.
    expect($sql)->toContain('order by "day" asc')
        ->and(array_keys($byDay))->toBe(['2026-05-10', '2026-05-21']);
});

it('agrupa o faturamento diário pelo dia do fuso informado, e não pelo dia UTC', function (): void {
    temporalAppointment(
        $this->clinic->id, $this->professional->id, $this->cleaning->id,
        '2026-05-11 01:00:00', AppointmentStatus::Completed, 80.00,
    );

    $emSaoPaulo = $this->repository->sumCompletedPriceByDayBetween(
        $this->clinic->id,
        CarbonImmutable::parse('2026-05-01 00:00:00'),
        CarbonImmutable::parse('2026-06-01 00:00:00'),
        'America/Sao_Paulo',
    );

    $emUtc = $this->repository->sumCompletedPriceByDayBetween(
        $this->clinic->id,
        CarbonImmutable::parse('2026-05-01 00:00:00'),
        CarbonImmutable::parse('2026-06-01 00:00:00'),
        'UTC',
    );

    expect($emSaoPaulo)->toBe(['2026-05-10' => 230.0, '2026-05-21' => 200.0])
        ->and($emUtc)->toBe(['2026-05-10' => 150.0, '2026-05-11' => 80.0, '2026-05-21' => 200.0]);
});

it('soma o faturamento por procedimento do período informado como CarbonImmutable', function (): void {
    $byProcedure = $this->repository->sumCompletedPriceByProcedureBetween(
        $this->clinic->id,
        CarbonImmutable::parse('2026-05-01 00:00:00'),
        CarbonImmutable::parse('2026-06-01 00:00:00'),
    );

    expect($byProcedure)->toBe([
        ['procedure_id' => $this->cleaning->id, 'name' => 'Limpeza de Pele', 'category' => null, 'is_deleted' => false, 'revenue' => 300.0, 'appointments_count' => 2],
        ['procedure_id' => $this->peeling->id, 'name' => 'Peeling', 'category' => null, 'is_deleted' => false, 'revenue' => 50.0, 'appointments_count' => 1],
    ]);
});

// ─── Paridade entre Carbon mutável e CarbonImmutable ─────────────────────────

it('responde igual para o mesmo instante em Carbon mutável e em CarbonImmutable', function (string $method): void {
    $call = function (CarbonInterface $from, CarbonInterface $until) use ($method): mixed {
        return match ($method) {
            'hasOverlap' => $this->repository->hasOverlap(
                $this->clinic->id, 'professional_id', $this->professional->id, $from, $until,
            ),
            'listForRange' => $this->repository->listForRange($this->clinic->id, $from, $until)->pluck('id')->all(),
            'activeBetween' => $this->repository->activeBetween($this->clinic->id, $from, $until)->pluck('id')->all(),
            'openStartingAfter' => $this->repository->openStartingAfter($this->clinic->id, $from)->pluck('id')->all(),
            'upcomingOpenForProfessional' => $this->repository
                ->upcomingOpenForProfessional($this->clinic->id, $this->professional->id, $from, 10)
                ->pluck('id')
                ->all(),
            'countByStatusBetween' => collect($this->repository->countByStatusBetween($this->clinic->id, $from, $until))->sortKeys()->all(),
            'countByStatusBetweenDoProfissional' => collect($this->repository->countByStatusBetween($this->clinic->id, $from, $until, $this->professional->id))->sortKeys()->all(),
            'sumCompletedPriceBetween' => $this->repository->sumCompletedPriceBetween($this->clinic->id, $from, $until),
            'sumCompletedPriceByDayBetween' => $this->repository->sumCompletedPriceByDayBetween($this->clinic->id, $from, $until, 'UTC'),
            'sumCompletedPriceByProcedureBetween' => $this->repository->sumCompletedPriceByProcedureBetween($this->clinic->id, $from, $until),
        };
    };

    $immutable = $call(
        CarbonImmutable::parse('2026-05-01 00:00:00'),
        CarbonImmutable::parse('2026-06-01 00:00:00'),
    );

    $mutable = $call(
        Carbon::parse('2026-05-01 00:00:00'),
        Carbon::parse('2026-06-01 00:00:00'),
    );

    expect($immutable)->toBe($mutable);
})->with([
    'hasOverlap',
    'listForRange',
    'activeBetween',
    'openStartingAfter',
    'upcomingOpenForProfessional',
    'countByStatusBetween',
    'countByStatusBetweenDoProfissional',
    'sumCompletedPriceBetween',
    'sumCompletedPriceByDayBetween',
    'sumCompletedPriceByProcedureBetween',
]);

it('não altera o Carbon mutável recebido como limite do período', function (): void {
    $from = Carbon::parse('2026-05-01 00:00:00');
    $until = Carbon::parse('2026-06-01 00:00:00');

    $this->repository->sumCompletedPriceBetween($this->clinic->id, $from, $until);
    $this->repository->sumCompletedPriceByDayBetween($this->clinic->id, $from, $until, 'UTC');
    $this->repository->listForRange($this->clinic->id, $from, $until);
    $this->repository->activeBetween($this->clinic->id, $from, $until);
    $this->repository->openStartingAfter($this->clinic->id, $from);
    $this->repository->upcomingOpenForProfessional($this->clinic->id, $this->professional->id, $from, 10);
    $this->repository->countByStatusBetween($this->clinic->id, $from, $until, $this->professional->id);
    $this->repository->hasOverlap($this->clinic->id, 'professional_id', $this->professional->id, $from, $until);

    expect($from->toDateTimeString())->toBe('2026-05-01 00:00:00')
        ->and($until->toDateTimeString())->toBe('2026-06-01 00:00:00');
});

// ─── Escopo de sobreposição do model ─────────────────────────────────────────

it('restringe a query de sobreposição por intervalo informado como CarbonImmutable', function (): void {
    $overlapping = Appointment::query()
        ->where('clinic_id', $this->clinic->id)
        ->overlapping(
            CarbonImmutable::parse('2026-05-10 09:30:00'),
            CarbonImmutable::parse('2026-05-10 11:30:00'),
        )
        ->orderBy('starts_at')
        ->pluck('id')
        ->all();

    expect($overlapping)->toBe([$this->completedMorning->id, $this->completedNoon->id]);
});

it('a query de sobreposição responde igual para CarbonImmutable e Carbon mutável', function (): void {
    $ids = fn (CarbonInterface $start, CarbonInterface $end): array => Appointment::query()
        ->where('clinic_id', $this->clinic->id)
        ->overlapping($start, $end)
        ->orderBy('starts_at')
        ->pluck('id')
        ->all();

    $immutable = $ids(
        CarbonImmutable::parse('2026-05-10 09:30:00'),
        CarbonImmutable::parse('2026-05-15 12:00:00'),
    );

    $mutable = $ids(
        Carbon::parse('2026-05-10 09:30:00'),
        Carbon::parse('2026-05-15 12:00:00'),
    );

    expect($immutable)->toBe($mutable)
        ->and($immutable)->not->toBeEmpty();
});
