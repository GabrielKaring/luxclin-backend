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
): Appointment {
    return Appointment::factory()->create([
        'clinic_id' => $clinicId ?? $test->clinic->id,
        'client_id' => $test->client->id,
        'professional_id' => $test->professional->id,
        'procedure_id' => $procedure->id,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addMinutes(30),
        'status' => $status,
    ]);
}

/**
 * @return list<array{0: string, 1: ?string, 2: ?int}>
 */
function transitionTriples(Collection $rows): array
{
    return $rows
        ->map(fn (object $row): array => [$row->procedure_id, $row->next_procedure_id, $row->days_to_next])
        ->sortBy(fn (array $triple): string => $triple[0].'|'.($triple[1] ?? ''))
        ->values()
        ->all();
}

/**
 * @param  list<array{0: string, 1: ?string, 2: ?int}>  $triples
 * @return list<array{0: string, 1: ?string, 2: ?int}>
 */
function sortedTriples(array $triples): array
{
    return collect($triples)
        ->sortBy(fn (array $triple): string => $triple[0].'|'.($triple[1] ?? ''))
        ->values()
        ->all();
}

describe('procedureTransitions', function (): void {
    it('liga cada procedimento à primeira ocorrência posterior de cada outro, uma linha por par, contando a repetição do próprio procedimento', function (): void {
        $start = $this->featureDate->subDays(300)->setTime(10, 0);
        $x = $this->procedureX->id;
        $y = $this->procedureY->id;

        transitionsAppointment($this, $this->procedureX, $start);
        transitionsAppointment($this, $this->procedureY, $start->addDays(10));
        transitionsAppointment($this, $this->procedureX, $start->addDays(20));
        transitionsAppointment($this, $this->procedureY, $start->addDays(30));

        $rows = $this->repository->procedureTransitions($this->clinic->id, $this->featureDate, [$this->client->id], TRANSITIONS_HORIZON_DAYS);

        expect(transitionTriples($rows))->toBe(sortedTriples([
            [$x, $y, 10],
            [$x, $x, 20],
            [$y, $x, 10],
            [$y, $y, 20],
        ]))
            ->and($rows->pluck('client_id')->unique()->all())->toBe([$this->client->id])
            ->and(CarbonImmutable::parse($rows->firstWhere('procedure_id', $x)->first_done_at)->equalTo($start))->toBeTrue()
            ->and(CarbonImmutable::parse($rows->firstWhere('procedure_id', $y)->first_done_at)->equalTo($start->addDays(10)))->toBeTrue();
    });

    it('conta o procedimento no dia 180 de calendário e descarta o do dia 181, independentemente da hora', function (): void {
        $start = $this->featureDate->subDays(400)->setTime(10, 0);

        transitionsAppointment($this, $this->procedureX, $start);
        transitionsAppointment($this, $this->procedureY, $start->addDays(180)->setTime(15, 0));
        transitionsAppointment($this, $this->procedureZ, $start->addDays(181)->setTime(8, 0));

        $rows = $this->repository->procedureTransitions($this->clinic->id, $this->featureDate, [$this->client->id], TRANSITIONS_HORIZON_DAYS);

        expect(transitionTriples($rows))->toBe(sortedTriples([
            [$this->procedureX->id, $this->procedureY->id, 180],
            [$this->procedureY->id, $this->procedureZ->id, 1],
            [$this->procedureZ->id, null, null],
        ]));
    });

    it('mantém numa linha com próximo e dias nulos quem só fez outro procedimento fora do horizonte', function (): void {
        $start = $this->featureDate->subDays(400)->setTime(10, 0);

        transitionsAppointment($this, $this->procedureX, $start);
        transitionsAppointment($this, $this->procedureY, $start->addDays(200));

        $rows = $this->repository->procedureTransitions($this->clinic->id, $this->featureDate, [$this->client->id], TRANSITIONS_HORIZON_DAYS);

        expect(transitionTriples($rows))->toBe(sortedTriples([
            [$this->procedureX->id, null, null],
            [$this->procedureY->id, null, null],
        ]));
    });

    it('conta o atendimento no próprio dia da feature_date e ignora o do dia seguinte', function (): void {
        transitionsAppointment($this, $this->procedureX, $this->featureDate->subDays(5)->setTime(10, 0));
        transitionsAppointment($this, $this->procedureY, $this->featureDate->setTime(23, 0));
        transitionsAppointment($this, $this->procedureZ, $this->featureDate->addDay()->setTime(0, 30));

        $rows = $this->repository->procedureTransitions($this->clinic->id, $this->featureDate, [$this->client->id], TRANSITIONS_HORIZON_DAYS);

        expect(transitionTriples($rows))->toBe(sortedTriples([
            [$this->procedureX->id, $this->procedureY->id, 5],
            [$this->procedureY->id, null, null],
        ]));
    });

    it('não usa atendimento não concluído como âncora nem como próximo procedimento', function (): void {
        $start = $this->featureDate->subDays(100)->setTime(10, 0);

        transitionsAppointment($this, $this->procedureZ, $start->subDays(10), AppointmentStatus::Pending);
        transitionsAppointment($this, $this->procedureX, $start);
        transitionsAppointment($this, $this->procedureY, $start->addDays(1), AppointmentStatus::Pending);
        transitionsAppointment($this, $this->procedureY, $start->addDays(2), AppointmentStatus::Confirmed);
        transitionsAppointment($this, $this->procedureY, $start->addDays(3), AppointmentStatus::Cancelled);
        transitionsAppointment($this, $this->procedureY, $start->addDays(4), AppointmentStatus::NoShow);

        $rows = $this->repository->procedureTransitions($this->clinic->id, $this->featureDate, [$this->client->id], TRANSITIONS_HORIZON_DAYS);

        expect(transitionTriples($rows))->toBe([[$this->procedureX->id, null, null]]);
    });

    it('ignora atendimentos de outra clínica, inclusive da mesma paciente', function (): void {
        $otherClinic = Clinic::factory()->create();
        $otherProcedure = Procedure::factory()->create(['clinic_id' => $otherClinic->id]);
        $start = $this->featureDate->subDays(100)->setTime(10, 0);

        transitionsAppointment($this, $this->procedureX, $start);
        transitionsAppointment($this, $otherProcedure, $start->addDays(5), clinicId: $otherClinic->id);
        transitionsAppointment($this, $otherProcedure, $start->subDays(5), clinicId: $otherClinic->id);

        $rows = $this->repository->procedureTransitions($this->clinic->id, $this->featureDate, [$this->client->id], TRANSITIONS_HORIZON_DAYS);

        expect(transitionTriples($rows))->toBe([[$this->procedureX->id, null, null]]);
    });
});

describe('firstAppointmentTransitions', function (): void {
    it('ancora no primeiro atendimento concluído e lista uma vez cada procedimento posterior dentro do horizonte, sem contar o do próprio primeiro atendimento', function (): void {
        $start = $this->featureDate->subDays(300)->setTime(10, 0);

        transitionsAppointment($this, $this->procedureY, $start->subDays(5), AppointmentStatus::Cancelled);
        transitionsAppointment($this, $this->procedureX, $start);
        transitionsAppointment($this, $this->procedureY, $start->addDays(10));
        transitionsAppointment($this, $this->procedureY, $start->addDays(20));
        transitionsAppointment($this, $this->procedureZ, $start->addDays(181));

        $rows = $this->repository->firstAppointmentTransitions($this->clinic->id, $this->featureDate, [$this->client->id], TRANSITIONS_HORIZON_DAYS);

        expect($rows)->toHaveCount(1)
            ->and($rows->first()->client_id)->toBe($this->client->id)
            ->and($rows->first()->next_procedure_id)->toBe($this->procedureY->id)
            ->and(CarbonImmutable::parse($rows->first()->first_done_at)->equalTo($start))->toBeTrue();
    });

    it('mantém numa linha com próximo nulo a paciente sem atendimento concluído depois do primeiro', function (): void {
        $start = $this->featureDate->subDays(30)->setTime(10, 0);

        transitionsAppointment($this, $this->procedureX, $start);
        transitionsAppointment($this, $this->procedureY, $start->addDays(3), AppointmentStatus::NoShow);

        $rows = $this->repository->firstAppointmentTransitions($this->clinic->id, $this->featureDate, [$this->client->id], TRANSITIONS_HORIZON_DAYS);

        expect($rows)->toHaveCount(1)
            ->and($rows->first()->client_id)->toBe($this->client->id)
            ->and($rows->first()->next_procedure_id)->toBeNull();
    });
});
