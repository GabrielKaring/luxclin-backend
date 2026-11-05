<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\DataSubjectRequest;
use App\Models\Procedure;
use App\Models\User;
use App\Repositories\Contracts\FeatureSourceRepositoryInterface;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\LazyCollection;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const CLIENT_BLOCK_HORIZON_DAYS = 180;

beforeEach(function (): void {
    $this->featureDate = CarbonImmutable::parse('2026-06-15');

    $this->travelTo($this->featureDate);

    $this->repository = app(FeatureSourceRepositoryInterface::class);

    $this->clinic = Clinic::factory()->create();
    $this->professional = User::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
});

afterEach(function (): void {
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
});

function clientBlockClient(string $clinicId, array $attributes = []): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    $client = User::factory()->create(array_merge(['clinic_id' => $clinicId], $attributes));
    $client->assignRole('client');

    app(PermissionRegistrar::class)->setPermissionsTeamId(null);

    return $client;
}

function clientBlockAppointment(
    string $clinicId,
    string $clientId,
    string $professionalId,
    Procedure $procedure,
    CarbonImmutable $startsAt,
): Appointment {
    return Appointment::factory()->create([
        'clinic_id' => $clinicId,
        'client_id' => $clientId,
        'professional_id' => $professionalId,
        'procedure_id' => $procedure->id,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addMinutes(30),
        'status' => AppointmentStatus::Completed,
    ]);
}

it('restringe appointmentAggregates e procedureHistory aos ids de cliente informados no bloco', function (): void {
    $clientA = clientBlockClient($this->clinic->id);
    $clientB = clientBlockClient($this->clinic->id);
    $start = $this->featureDate->subDays(10)->setTime(10, 0);

    clientBlockAppointment($this->clinic->id, $clientA->id, $this->professional->id, $this->procedure, $start);
    clientBlockAppointment($this->clinic->id, $clientB->id, $this->professional->id, $this->procedure, $start->addHour());

    $onlyA = $this->repository->appointmentAggregates($this->clinic->id, $this->featureDate, [$clientA->id]);
    $both = $this->repository->appointmentAggregates($this->clinic->id, $this->featureDate, [$clientA->id, $clientB->id]);

    expect($onlyA->keys()->all())->toBe([$clientA->id])
        ->and($both->keys()->sort()->values()->all())->toBe(collect([$clientA->id, $clientB->id])->sort()->values()->all());

    $historyOnlyA = $this->repository->procedureHistory($this->clinic->id, $this->featureDate, [$clientA->id]);
    $historyBoth = $this->repository->procedureHistory($this->clinic->id, $this->featureDate, [$clientA->id, $clientB->id]);

    expect($historyOnlyA->pluck('client_id')->unique()->all())->toBe([$clientA->id])
        ->and($historyBoth->pluck('client_id')->unique()->sort()->values()->all())
        ->toBe(collect([$clientA->id, $clientB->id])->sort()->values()->all());
});

it('não traz transição de cliente fora do bloco nem usa seu atendimento como próximo de outra cliente', function (): void {
    $clientA = clientBlockClient($this->clinic->id);
    $clientB = clientBlockClient($this->clinic->id);
    $procedureY = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
    $start = $this->featureDate->subDays(300)->setTime(10, 0);

    clientBlockAppointment($this->clinic->id, $clientA->id, $this->professional->id, $this->procedure, $start);
    clientBlockAppointment($this->clinic->id, $clientA->id, $this->professional->id, $this->procedure, $start->addDays(20));
    clientBlockAppointment($this->clinic->id, $clientB->id, $this->professional->id, $this->procedure, $start->addHour());
    clientBlockAppointment($this->clinic->id, $clientB->id, $this->professional->id, $procedureY, $start->addDays(5));

    $transitions = $this->repository->procedureTransitions(
        $this->clinic->id,
        $this->featureDate,
        [$clientA->id],
        CLIENT_BLOCK_HORIZON_DAYS,
    );

    $nextDay = $this->repository->nextDayProcedures(
        $this->clinic->id,
        $this->featureDate,
        [$clientA->id],
        CLIENT_BLOCK_HORIZON_DAYS,
    );

    expect($transitions->map(fn (object $row): array => [$row->client_id, $row->next_procedure_id, $row->days_to_next])->all())
        ->toBe([[$clientA->id, $this->procedure->id, 20]])
        ->and($nextDay->map(fn (object $row): array => [$row->client_id, $row->next_procedure_id])->all())
        ->toBe([[$clientA->id, $this->procedure->id]]);
});

describe('eligibleClients', function (): void {
    it('devolve uma LazyCollection em ordem crescente de id só com quem é elegível', function (): void {
        $eligible = collect([
            clientBlockClient($this->clinic->id),
            clientBlockClient($this->clinic->id),
        ])->sortBy('id')->values();

        clientBlockClient($this->clinic->id, ['anonymized_at' => now()]);

        $createdAfterCut = clientBlockClient($this->clinic->id);
        $createdAfterCut->forceFill(['created_at' => $this->featureDate->addDay()])->save();

        $withDeletionRequest = clientBlockClient($this->clinic->id);
        DataSubjectRequest::factory()->deletion()->create([
            'clinic_id' => $this->clinic->id,
            'client_id' => $withDeletionRequest->id,
        ]);

        $otherClinic = Clinic::factory()->create();
        clientBlockClient($otherClinic->id);

        app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
        $nonClient = User::factory()->create(['clinic_id' => $this->clinic->id]);
        $nonClient->assignRole('professional');
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);

        $result = $this->repository->eligibleClients($this->clinic->id, $this->featureDate);

        expect($result)->toBeInstanceOf(LazyCollection::class);

        $ids = $result->pluck('id')->all();

        expect($ids)->toBe($eligible->pluck('id')->all());
    });
});
