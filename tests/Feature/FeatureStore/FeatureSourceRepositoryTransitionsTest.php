<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\User;
use App\Repositories\Contracts\FeatureSourceRepositoryInterface;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;

uses(RefreshDatabase::class);

const TRANSITIONS_HORIZON_DAYS = 180;

beforeEach(function (): void {
    $this->featureDate = CarbonImmutable::parse('2026-06-15');
    $this->repository = app(FeatureSourceRepositoryInterface::class);

    $this->clinic = Clinic::factory()->create();
    $this->professional = User::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->client = User::factory()->create(['clinic_id' => $this->clinic->id]);

    $this->procedureX = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->procedureY = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->procedureZ = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
});

function transitionsAppointment(
    object $test,
    Procedure $procedure,
    CarbonImmutable $startsAt,
    AppointmentStatus $status = AppointmentStatus::Completed,
    ?string $clinicId = null,
    ?User $client = null,
): Appointment {
    return Appointment::factory()->create([
        'clinic_id' => $clinicId ?? $test->clinic->id,
        'client_id' => ($client ?? $test->client)->id,
        'professional_id' => $test->professional->id,
        'procedure_id' => $procedure->id,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addMinutes(30),
        'status' => $status,
    ]);
}

/**
 * @return list<array{0: string, 1: string, 2: int}>
 */
function transitionTriples(Collection $rows): array
{
    return sortedTriples($rows
        ->map(fn (object $row): array => [$row->procedure_id, $row->next_procedure_id, $row->days_to_next])
        ->all());
}

/**
 * @param  list<array{0: string, 1: string, 2: int}>  $triples
 * @return list<array{0: string, 1: string, 2: int}>
 */
function sortedTriples(array $triples): array
{
    return collect($triples)
        ->sortBy(fn (array $triple): string => $triple[0].'|'.$triple[1])
        ->values()
        ->all();
}

function transitionsOf(object $test, ?array $clientIds = null): Collection
{
    return $test->repository->procedureTransitions(
        $test->clinic->id,
        $test->featureDate,
        $clientIds ?? [$test->client->id],
        TRANSITIONS_HORIZON_DAYS,
    );
}

describe('procedureTransitions', function (): void {
    it('liga todo procedimento de um dia de atendimento a cada procedimento do dia de atendimento seguinte, sem tomar o procedimento extra do mesmo dia nem o de um retorno posterior como próximo', function (): void {
        $start = $this->featureDate->subDays(300)->setTime(10, 0);

        transitionsAppointment($this, $this->procedureX, $start);
        transitionsAppointment($this, $this->procedureY, $start->setTime(15, 0));
        transitionsAppointment($this, $this->procedureZ, $start->addDays(10));
        transitionsAppointment($this, $this->procedureY, $start->addDays(20));

        expect(transitionTriples(transitionsOf($this)))->toBe(sortedTriples([
            [$this->procedureX->id, $this->procedureZ->id, 10],
            [$this->procedureY->id, $this->procedureZ->id, 10],
            [$this->procedureZ->id, $this->procedureY->id, 10],
        ]))
            ->and(transitionsOf($this)->pluck('client_id')->unique()->all())->toBe([$this->client->id]);
    });

    it('devolve uma linha por paciente e par, com os dias da transição mais recente, e conta a repetição do próprio procedimento', function (): void {
        $start = $this->featureDate->subDays(300)->setTime(10, 0);

        transitionsAppointment($this, $this->procedureX, $start);
        transitionsAppointment($this, $this->procedureY, $start->addDays(10));
        transitionsAppointment($this, $this->procedureX, $start->addDays(20));
        transitionsAppointment($this, $this->procedureY, $start->addDays(50));
        transitionsAppointment($this, $this->procedureY, $start->addDays(57));

        expect(transitionTriples(transitionsOf($this)))->toBe(sortedTriples([
            [$this->procedureX->id, $this->procedureY->id, 30],
            [$this->procedureY->id, $this->procedureX->id, 10],
            [$this->procedureY->id, $this->procedureY->id, 7],
        ]));
    });

    it('conta o retorno no dia 180 de calendário e não o do dia 181, independentemente da hora', function (): void {
        $start = $this->featureDate->subDays(500)->setTime(10, 0);

        transitionsAppointment($this, $this->procedureX, $start);
        transitionsAppointment($this, $this->procedureY, $start->addDays(180)->setTime(23, 30));
        transitionsAppointment($this, $this->procedureZ, $start->addDays(361)->setTime(8, 0));

        expect(transitionTriples(transitionsOf($this)))->toBe([
            [$this->procedureX->id, $this->procedureY->id, 180],
        ]);
    });

    it('conta o retorno no próprio dia da feature_date e ignora o atendimento do dia seguinte', function (): void {
        transitionsAppointment($this, $this->procedureX, $this->featureDate->subDays(5)->setTime(10, 0));
        transitionsAppointment($this, $this->procedureY, $this->featureDate->setTime(23, 0));
        transitionsAppointment($this, $this->procedureZ, $this->featureDate->addDay()->setTime(0, 30));

        expect(transitionTriples(transitionsOf($this)))->toBe([
            [$this->procedureX->id, $this->procedureY->id, 5],
        ]);
    });

    it('não toma atendimento não concluído como dia de atendimento: nem âncora, nem próximo, nem interrupção da sequência', function (AppointmentStatus $status): void {
        $start = $this->featureDate->subDays(100)->setTime(10, 0);

        transitionsAppointment($this, $this->procedureZ, $start->subDays(10), $status);
        transitionsAppointment($this, $this->procedureX, $start);
        transitionsAppointment($this, $this->procedureZ, $start->addDays(2), $status);
        transitionsAppointment($this, $this->procedureY, $start->addDays(5));

        expect(transitionTriples(transitionsOf($this)))->toBe([
            [$this->procedureX->id, $this->procedureY->id, 5],
        ]);
    })->with([
        'pendente' => [AppointmentStatus::Pending],
        'confirmado' => [AppointmentStatus::Confirmed],
        'cancelado' => [AppointmentStatus::Cancelled],
        'falta' => [AppointmentStatus::NoShow],
    ]);

    it('ignora atendimentos de outra clínica, inclusive da mesma paciente e entre dois dias de atendimento desta', function (): void {
        $otherClinic = Clinic::factory()->create();
        $otherProcedure = Procedure::factory()->create(['clinic_id' => $otherClinic->id]);
        $start = $this->featureDate->subDays(100)->setTime(10, 0);

        transitionsAppointment($this, $otherProcedure, $start->subDays(5), clinicId: $otherClinic->id);
        transitionsAppointment($this, $this->procedureX, $start);
        transitionsAppointment($this, $otherProcedure, $start->addDays(3), clinicId: $otherClinic->id);
        transitionsAppointment($this, $this->procedureY, $start->addDays(8));
        transitionsAppointment($this, $otherProcedure, $start->addDays(9), clinicId: $otherClinic->id);

        expect(transitionTriples(transitionsOf($this)))->toBe([
            [$this->procedureX->id, $this->procedureY->id, 8],
        ]);
    });
});

describe('nextDayProcedures', function (): void {
    it('lista uma vez por paciente cada procedimento feito no dia seguinte de qualquer transição, sem o do primeiro dia nem a paciente que não voltou', function (): void {
        $start = $this->featureDate->subDays(300)->setTime(10, 0);
        $withoutReturn = User::factory()->create(['clinic_id' => $this->clinic->id]);
        $tooLate = User::factory()->create(['clinic_id' => $this->clinic->id]);

        transitionsAppointment($this, $this->procedureX, $start);
        transitionsAppointment($this, $this->procedureY, $start->addDays(10));
        transitionsAppointment($this, $this->procedureZ, $start->addDays(20));
        transitionsAppointment($this, $this->procedureY, $start->addDays(30));
        transitionsAppointment($this, $this->procedureX, $start->addHour(), client: $withoutReturn);
        transitionsAppointment($this, $this->procedureX, $start->addHours(2), client: $tooLate);
        transitionsAppointment($this, $this->procedureY, $start->addDays(181), client: $tooLate);

        $rows = $this->repository->nextDayProcedures(
            $this->clinic->id,
            $this->featureDate,
            [$this->client->id, $withoutReturn->id, $tooLate->id],
            TRANSITIONS_HORIZON_DAYS,
        );

        expect($rows->map(fn (object $row): array => [$row->client_id, $row->next_procedure_id])->sortBy(1)->values()->all())
            ->toBe(collect([
                [$this->client->id, $this->procedureY->id],
                [$this->client->id, $this->procedureZ->id],
            ])->sortBy(1)->values()->all());
    });
});
